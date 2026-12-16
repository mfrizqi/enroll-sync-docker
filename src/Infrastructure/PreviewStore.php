<?php

declare(strict_types=1);

namespace EnrolmentSync\Infrastructure;

use EnrolmentSync\Core\Action;
use EnrolmentSync\Core\CsvReader;
use EnrolmentSync\Core\ExistingEnrolments;
use EnrolmentSync\Core\ImportPlanner;
use EnrolmentSync\Core\ImportSummary;
use EnrolmentSync\Core\Reason;

/**
 * Keeps each uploaded file together with its preview on disk, so apply works on exactly the file that was
 * previewed and the UI can page through 200k rows without holding them in memory.
 * Layout: <root>/previews/<id>/{upload.csv, rows.ndjson, rejects.csv, meta.json}
 */
final class PreviewStore
{
    private const ID_PATTERN = '/^[a-f0-9]{32}$/';

    public function __construct(
        private readonly string $root,
        private readonly int $ttlSeconds = 86400,
        private readonly ImportPlanner $planner = new ImportPlanner(),
        private readonly CsvReader $reader = new CsvReader(),
    ) {
    }

    public static function isValidId(string $id): bool
    {
        return preg_match(self::ID_PATTERN, $id) === 1;
    }

    /**
     * @return array<string, mixed> the preview meta (never contains server paths)
     * @throws \EnrolmentSync\Core\ImportInputException
     */
    public function create(string $sourcePath, string $originalName, ExistingEnrolments $existing): array
    {
        $this->purgeExpired();
        $id = bin2hex(random_bytes(16));
        $dir = $this->dir($id);
        if (!@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('Preview storage is not writable.');
        }

        try {
            $upload = $dir . '/upload.csv';
            if (!copy($sourcePath, $upload)) {
                throw new \RuntimeException('Could not store the uploaded file.');
            }
            $summary = $this->writePreview($upload, $dir, $existing, $rejects);
            $meta = [
                'id' => $id,
                'filename' => $this->safeName($originalName),
                'size' => filesize($upload),
                'sha256' => hash_file('sha256', $upload),
                'created_at' => gmdate('c'),
                'status' => 'previewed',
                'applied_at' => null,
                'summary' => $summary->toArray(),
                'reasons' => $summary->reasons,
                'rejects_count' => $rejects,
            ];
            $this->writeMeta($id, $meta);

            return $meta;
        } catch (\Throwable $e) {
            $this->remove($dir);
            throw $e;
        }
    }

    /** @return array<string, mixed>|null */
    public function find(string $id): ?array
    {
        if (!self::isValidId($id) || !is_file($this->dir($id) . '/meta.json')) {
            return null;
        }
        $meta = json_decode((string) file_get_contents($this->dir($id) . '/meta.json'), true);

        return is_array($meta) ? $meta : null;
    }

    public function uploadPath(string $id): string
    {
        return $this->dir($id) . '/upload.csv';
    }

    public function rejectsPath(string $id): string
    {
        return $this->dir($id) . '/rejects.csv';
    }

    public function markApplied(string $id, ImportSummary $summary): void
    {
        $meta = $this->find($id);
        if ($meta === null) {
            return;
        }
        $meta['status'] = 'applied';
        $meta['applied_at'] = gmdate('c');
        $meta['applied_summary'] = $summary->toArray();
        $this->writeMeta($id, $meta);
    }

    /**
     * Streams rows.ndjson once; memory stays flat. total counts every match, not just the page.
     *
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function rows(string $id, ?Action $action, ?Reason $reason, string $search, int $page, int $perPage): array
    {
        $handle = fopen($this->dir($id) . '/rows.ndjson', 'rb');
        if ($handle === false) {
            return ['rows' => [], 'total' => 0];
        }
        $search = mb_strtolower(trim($search));
        $offset = ($page - 1) * $perPage;
        $total = 0;
        $rows = [];

        try {
            while (($line = fgets($handle)) !== false) {
                $row = json_decode($line, true);
                if (!is_array($row)
                    || ($action !== null && $row['action'] !== $action->value)
                    || ($reason !== null && $row['reason'] !== $reason->value)
                    || ($search !== '' && !str_contains(mb_strtolower((string) ($row['email'] ?? '')), $search))) {
                    continue;
                }
                if ($total >= $offset && count($rows) < $perPage) {
                    $rows[] = $row;
                }
                $total++;
            }
        } finally {
            fclose($handle);
        }

        return ['rows' => $rows, 'total' => $total];
    }

    public function purgeExpired(): void
    {
        foreach (glob($this->root . '/previews/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $meta = $dir . '/meta.json';
            $touched = @filemtime(is_file($meta) ? $meta : $dir);
            if ($touched !== false && $touched < time() - $this->ttlSeconds) {
                $this->remove($dir);
            }
        }
    }

    private function writePreview(string $upload, string $dir, ExistingEnrolments $existing, ?int &$rejects): ImportSummary
    {
        $ndjson = fopen($dir . '/rows.ndjson', 'wb');
        $csv = fopen($dir . '/rejects.csv', 'wb');
        if ($ndjson === false || $csv === false) {
            throw new \RuntimeException('Preview storage is not writable.');
        }
        fputcsv($csv, array_merge(['line', 'action', 'reason', 'problems'], CsvReader::REQUIRED_COLUMNS), ',', '"', '');

        $summary = new ImportSummary();
        $rejects = 0;
        $raws = $this->reader->rows($upload); // same numbering as the planner, so the two stay in lockstep

        try {
            foreach ($this->planner->plan($upload, $existing) as $row) {
                $summary->add($row);
                $raw = $raws->current();
                $fields = $raw !== null && $raw->line === $row->line ? $raw->fields : [];

                fwrite($ndjson, json_encode([
                    'line' => $row->line,
                    'action' => $row->action->value,
                    'reason' => $row->reason->value,
                    'detail' => $row->detail,
                    'problems' => array_map(static fn ($p) => $p->toArray(), $row->problems),
                    'changes' => $row->changes,
                    'email' => $row->record?->email ?? trim((string) ($fields['email'] ?? '')),
                    'course_code' => $row->record?->courseCode ?? trim((string) ($fields['course_code'] ?? '')),
                    'role' => $row->record?->role ?? trim((string) ($fields['role'] ?? '')),
                    'status' => $row->record?->status ?? trim((string) ($fields['status'] ?? '')),
                ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . "\n");

                if ($this->needsFixing($row)) {
                    $rejects++;
                    $message = $row->problems !== []
                        ? implode('; ', array_map(static fn ($p) => $p->message, $row->problems))
                        : 'The same email and course appear in this file with different roles';
                    $values = array_map(static fn (string $c): string => (string) ($fields[$c] ?? ''), CsvReader::REQUIRED_COLUMNS);
                    fputcsv($csv, array_merge([$row->line, $row->action->value, $row->reason->value, $message], $values), ',', '"', '');
                }
                $raws->next();
            }
        } finally {
            fclose($ndjson);
            fclose($csv);
        }

        return $summary;
    }

    /** Rows with data problems (validation failures, role conflicts). Duplicates and stale rows are expected noise. */
    private function needsFixing(\EnrolmentSync\Core\ClassifiedRow $row): bool
    {
        return $row->action === Action::Conflict || $row->problems !== [];
    }

    private function dir(string $id): string
    {
        return $this->root . '/previews/' . $id;
    }

    /** @param array<string, mixed> $meta */
    private function writeMeta(string $id, array $meta): void
    {
        $path = $this->dir($id) . '/meta.json';
        file_put_contents($path . '.tmp', json_encode($meta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        rename($path . '.tmp', $path);
    }

    private function safeName(string $name): string
    {
        $name = preg_replace('/[\p{Cc}\p{Cf}]/u', '', basename(str_replace('\\', '/', $name))) ?? '';

        return mb_substr($name === '' ? 'upload.csv' : $name, 0, 200);
    }

    private function remove(string $dir): void
    {
        foreach (glob($dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    }
}
