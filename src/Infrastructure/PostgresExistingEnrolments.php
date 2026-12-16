<?php

declare(strict_types=1);

namespace EnrolmentSync\Infrastructure;

use EnrolmentSync\Core\EnrolmentRecord;
use EnrolmentSync\Core\ExistingEnrolments;

/** Read-only lookup. The connection is opened lazily, so files that fail early never touch the database. */
final class PostgresExistingEnrolments implements ExistingEnrolments
{
    private ?\PDO $pdo = null;
    private ?bool $tableExists = null;

    /** @param \Closure(): \PDO $connect */
    public function __construct(private readonly \Closure $connect, private readonly JsonLogger $logger)
    {
    }

    public function findByKeys(array $keys): array
    {
        try {
            $pdo = $this->pdo ??= ($this->connect)();
            if ($this->tableExists === null) {
                $this->tableExists = (bool) $pdo->query("SELECT to_regclass('public.enrolments') IS NOT NULL")->fetchColumn();
            }
            if (!$this->tableExists) {
                return []; // no schema yet == empty database
            }

            $pairs = [];
            foreach ($keys as $key) {
                [$email, $course] = explode("\0", $key, 2);
                $pairs[] = ['e' => $email, 'c' => $course];
            }
            $stmt = $pdo->prepare(
                'SELECT t.email, t.course_code, t.role, t.first_name, t.last_name, t.status,
                        EXTRACT(EPOCH FROM t.starts_at)::bigint AS starts_at,
                        EXTRACT(EPOCH FROM t.ends_at)::bigint AS ends_at,
                        EXTRACT(EPOCH FROM t.source_updated_at)::bigint AS source_updated_at
                   FROM jsonb_to_recordset(CAST(:keys AS jsonb)) AS k(e text, c text)
                   JOIN enrolments t ON t.email = k.e AND t.course_code = k.c',
            );
            $stmt->execute(['keys' => json_encode($pairs, JSON_THROW_ON_ERROR)]);

            $found = [];
            foreach ($stmt as $r) {
                $record = new EnrolmentRecord(
                    $r['email'], $r['course_code'], $r['role'], $r['first_name'], $r['last_name'],
                    (int) $r['starts_at'], (int) $r['ends_at'], $r['status'], (int) $r['source_updated_at'],
                );
                $found[$record->key()] = $record;
            }

            return $found;
        } catch (\PDOException $e) {
            $this->logger->log('error', 'db.lookup_failed', ['error' => $e->getMessage()]);
            throw new DatabaseException('A database query failed while reading existing enrolments. See the log for details.');
        }
    }
}
