<?php

declare(strict_types=1);

namespace EnrolmentSync\Infrastructure;

use EnrolmentSync\Core\Action;
use EnrolmentSync\Core\EnrolmentRecord;
use EnrolmentSync\Core\ImportInputException;
use EnrolmentSync\Core\ImportPlanner;
use EnrolmentSync\Core\ImportSummary;

/**
 * Applies an import in ONE transaction, so a failure leaves the database untouched.
 *
 * - Imports are serialised with a transaction-scoped advisory lock (waits, then times out cleanly).
 * - Decisions come from ImportPlanner, the same code the preview uses, read inside the transaction.
 * - Writes are batched upserts guarded by source_updated_at, so an older value can never overwrite a newer one
 *   even if something outside this lock wrote in between.
 * - Unchanged rows are not written at all, which is what makes re-imports idempotent.
 */
final class ImportApplier
{
    private const LOCK_KEY = 7420014;
    private const LOCK_TIMEOUT = '30s';

    public function __construct(
        private readonly \PDO $pdo,
        private readonly JsonLogger $logger,
        private readonly ImportPlanner $planner = new ImportPlanner(),
        private readonly int $batchSize = 1000,
    ) {
    }

    /**
     * @throws ImportInputException the file is unusable
     * @throws DatabaseException    nothing was written
     */
    public function apply(string $path): ImportSummary
    {
        $summary = new ImportSummary();
        $existing = new PostgresExistingEnrolments(fn (): \PDO => $this->pdo, $this->logger);

        try {
            $this->pdo->beginTransaction();
            $this->pdo->exec('SET LOCAL lock_timeout = ' . $this->pdo->quote(self::LOCK_TIMEOUT));
            $this->pdo->prepare('SELECT pg_advisory_xact_lock(?)')->execute([self::LOCK_KEY]);

            $batch = [];
            foreach ($this->planner->plan($path, $existing) as $row) {
                $summary->add($row);
                if (($row->action === Action::Create || $row->action === Action::Update) && $row->record !== null) {
                    $batch[] = $row->record;
                    if (count($batch) >= $this->batchSize) {
                        $this->flush($batch, $summary);
                        $batch = [];
                    }
                }
            }
            $this->flush($batch, $summary);
            $this->pdo->commit();
        } catch (\PDOException $e) {
            $this->rollBack();
            $this->logger->log('error', 'import.apply_failed', ['sqlstate' => $e->getCode(), 'error' => $e->getMessage()]);
            if ($e->getCode() === '55P03') {
                throw new ImportBusyException('Another import is still running. Nothing was changed; try again shortly.');
            }
            throw new DatabaseException(match ($e->getCode()) {
                '42P01' => 'The database schema is missing. Run "php bin/sync create-schema" first. Nothing was changed.',
                default => 'The import failed and was rolled back; no data was changed. See the log for details.',
            });
        } catch (\Throwable $e) {
            $this->rollBack();
            throw $e;
        }

        return $summary;
    }

    private function rollBack(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    /** @param list<EnrolmentRecord> $batch keys are unique within a file, so ON CONFLICT never hits one row twice */
    private function flush(array $batch, ImportSummary $summary): void
    {
        if ($batch === []) {
            return;
        }
        $payload = array_map(static fn (EnrolmentRecord $r): array => [
            'email' => $r->email,
            'course_code' => $r->courseCode,
            'role' => $r->role,
            'first_name' => $r->firstName,
            'last_name' => $r->lastName,
            'starts_at' => $r->startsAt,
            'ends_at' => $r->endsAt,
            'status' => $r->status,
            'source_updated_at' => $r->sourceUpdatedAt,
        ], $batch);

        $stmt = $this->pdo->prepare(
            'INSERT INTO enrolments AS t
                    (email, course_code, role, first_name, last_name, starts_at, ends_at, status, source_updated_at)
             SELECT x.email, x.course_code, x.role, x.first_name, x.last_name,
                    to_timestamp(x.starts_at), to_timestamp(x.ends_at), x.status, to_timestamp(x.source_updated_at)
               FROM jsonb_to_recordset(CAST(:rows AS jsonb))
                    AS x(email text, course_code text, role text, first_name text, last_name text,
                         starts_at bigint, ends_at bigint, status text, source_updated_at bigint)
             ON CONFLICT (email, course_code) DO UPDATE SET
                    role = EXCLUDED.role,
                    first_name = EXCLUDED.first_name,
                    last_name = EXCLUDED.last_name,
                    starts_at = EXCLUDED.starts_at,
                    ends_at = EXCLUDED.ends_at,
                    status = EXCLUDED.status,
                    source_updated_at = EXCLUDED.source_updated_at,
                    updated_at = now()
              WHERE t.source_updated_at <= EXCLUDED.source_updated_at',
        );
        $stmt->execute(['rows' => json_encode($payload, JSON_THROW_ON_ERROR)]);

        $refused = count($batch) - $stmt->rowCount();
        if ($refused > 0) {
            $summary->guardSkipped += $refused;
            $this->logger->log('warning', 'import.guard_skipped', ['rows' => $refused]);
        }
    }
}
