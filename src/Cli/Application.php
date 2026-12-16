<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use EnrolmentSync\Core\Action;
use EnrolmentSync\Core\ClassifiedRow;
use EnrolmentSync\Core\ExistingEnrolments;
use EnrolmentSync\Core\ImportInputException;
use EnrolmentSync\Core\ImportPlanner;
use EnrolmentSync\Core\ImportSummary;
use EnrolmentSync\Infrastructure\ConfigException;
use EnrolmentSync\Infrastructure\DatabaseException;
use EnrolmentSync\Infrastructure\JsonLogger;

/** Thin CLI adapter: parses arguments and prints what the import core decides. No business rules here. */
final class Application
{
    private const USAGE = <<<'TXT'
Usage:
  php bin/sync import --file <csv> [--dry-run] [--format=json|text]
  php bin/sync create-schema

Exit codes: 0 ok, 1 failed (file, database or configuration), 2 invalid arguments.
TXT;

    /**
     * @param resource $out
     * @param resource $err
     * @param \Closure(): ExistingEnrolments $existing
     * @param \Closure(): void $installSchema
     * @param \Closure(string): ImportSummary $applyImport
     */
    public function __construct(
        private $out,
        private $err,
        private readonly \Closure $existing,
        private readonly \Closure $installSchema,
        private readonly \Closure $applyImport,
        private readonly JsonLogger $logger,
    ) {
    }

    /** @param list<string> $args arguments after the script name */
    public function run(array $args): int
    {
        try {
            $command = $args[0] ?? null;
            if ($command === '-h' || $command === '--help' || $command === 'help') {
                fwrite($this->out, self::USAGE . "\n");

                return 0;
            }

            return match ($command) {
                'import' => $this->import(array_slice($args, 1)),
                'create-schema' => $this->createSchema(array_slice($args, 1)),
                null => throw new UsageException('No command given.'),
                default => throw new UsageException("Unknown command '{$command}'."),
            };
        } catch (UsageException $e) {
            fwrite($this->err, 'Error: ' . $e->getMessage() . "\n\n" . self::USAGE . "\n");

            return 2;
        } catch (ImportInputException | DatabaseException | ConfigException $e) {
            fwrite($this->err, 'Error: ' . $e->getMessage() . "\n");

            return 1;
        } catch (\Throwable $e) {
            $this->logger->log('error', 'cli.unexpected', ['class' => $e::class, 'error' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
            fwrite($this->err, "Error: an unexpected error occurred. See the log for details.\n");

            return 70;
        }
    }

    /** @param list<string> $args */
    private function createSchema(array $args): int
    {
        if ($args !== []) {
            throw new UsageException("create-schema takes no arguments (got '{$args[0]}').");
        }
        ($this->installSchema)();
        fwrite($this->out, "Schema is up to date.\n");

        return 0;
    }

    /** @param list<string> $args */
    private function import(array $args): int
    {
        ['file' => $file, 'dryRun' => $dryRun, 'format' => $format] = $this->parseImportArgs($args);

        if (!$dryRun) {
            return $this->applyAndReport($file, $format);
        }

        $started = microtime(true);
        $this->logger->log('info', 'import.preview_started', ['file' => basename($file), 'format' => $format]);

        $counts = [];
        $total = 0;
        $opened = false;
        $rows = (new ImportPlanner())->plan($file, ($this->existing)());

        if ($format === 'text') {
            fwrite($this->out, "Dry run: nothing will be written.\n\n");
        }
        foreach ($rows as $row) {
            if ($format === 'json') {
                fwrite($this->out, ($opened ? ',' : '{"rows":[') . json_encode($row->toCli(), JSON_THROW_ON_ERROR));
                $opened = true;
            } else {
                fwrite($this->out, $this->textLine($row) . "\n");
            }
            $counts[$row->action->value] = ($counts[$row->action->value] ?? 0) + 1;
            $total++;
        }

        if ($format === 'json') {
            fwrite($this->out, ($opened ? '' : '{"rows":[') . "]}\n");
        } else {
            fwrite($this->out, "\n" . $this->summary($total, $counts) . "\n");
        }

        $this->logger->log('info', 'import.preview_finished', [
            'file' => basename($file),
            'rows' => $total,
            'counts' => $counts,
            'seconds' => round(microtime(true) - $started, 3),
            'peak_memory_mb' => round(memory_get_peak_usage(true) / 1048576, 1),
        ]);

        return 0;
    }

    private function applyAndReport(string $file, string $format): int
    {
        $started = microtime(true);
        $this->logger->log('info', 'import.apply_started', ['file' => basename($file)]);
        $summary = ($this->applyImport)($file);
        $this->logger->log('info', 'import.apply_finished', [
            'file' => basename($file),
            'summary' => $summary->toArray(),
            'guard_skipped' => $summary->guardSkipped,
            'seconds' => round(microtime(true) - $started, 3),
            'peak_memory_mb' => round(memory_get_peak_usage(true) / 1048576, 1),
        ]);

        if ($format === 'json') {
            fwrite($this->out, json_encode(['summary' => $summary->toArray()], JSON_THROW_ON_ERROR) . "\n");
        } else {
            fwrite($this->out, 'Import applied. ' . $this->summary($summary->total, $summary->actions) . "\n");
        }

        return 0;
    }

    /**
     * @param list<string> $args
     * @return array{file: string, dryRun: bool, format: string}
     */
    private function parseImportArgs(array $args): array
    {
        $file = null;
        $dryRun = false;
        $format = 'text';

        for ($i = 0, $n = count($args); $i < $n; $i++) {
            $arg = $args[$i];
            if ($arg === '--dry-run') {
                $dryRun = true;
                continue;
            }
            if (!str_starts_with($arg, '--')) {
                throw new UsageException("Unexpected argument '{$arg}'.");
            }

            [$name, $value] = str_contains($arg, '=') ? explode('=', $arg, 2) : [$arg, null];
            if ($name !== '--file' && $name !== '--format') {
                throw new UsageException("Unknown option '{$name}'.");
            }
            if ($value === null) {
                $value = $args[$i + 1] ?? null;
                if ($value === null || str_starts_with($value, '--')) {
                    throw new UsageException("Option {$name} requires a value.");
                }
                $i++;
            }
            if ($value === '') {
                throw new UsageException("Option {$name} requires a value.");
            }

            if ($name === '--file') {
                $file = $value;
            } else {
                if (!in_array($value, ['json', 'text'], true)) {
                    throw new UsageException("Invalid --format '{$value}': use json or text.");
                }
                $format = $value;
            }
        }

        if ($file === null) {
            throw new UsageException('Option --file <csv> is required.');
        }

        return ['file' => $file, 'dryRun' => $dryRun, 'format' => $format];
    }

    private function textLine(ClassifiedRow $row): string
    {
        $note = match (true) {
            $row->problems !== [] => implode('; ', array_map(static fn ($p) => $p->message, $row->problems)),
            $row->action === Action::Update => 'changes: ' . implode(', ', $row->changes),
            $row->detail === 'stale_vs_db' => 'stored data is newer; kept as is',
            $row->action === Action::Conflict => 'same email and course appear with different roles',
            $row->action === Action::Skip => 'same email, course and role appeared earlier in the file',
            default => '',
        };

        return rtrim(sprintf('line %-7d %-10s %-22s %s', $row->line, $row->action->value, $row->reason->value, $note));
    }

    /** @param array<string, int> $counts */
    private function summary(int $total, array $counts): string
    {
        $parts = [];
        foreach (Action::cases() as $action) {
            $parts[] = sprintf('%s %d', $action->value, $counts[$action->value] ?? 0);
        }

        return sprintf('%d row(s): %s', $total, implode(', ', $parts));
    }
}
