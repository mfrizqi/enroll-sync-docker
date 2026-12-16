<?php

declare(strict_types=1);

namespace EnrolmentSync\Core;

/**
 * Turns a CSV file into one ClassifiedRow per data row, in file order, without writing anything.
 * Memory: two compact hash maps (one entry per distinct email+course) plus one chunk of rows.
 */
final class ImportPlanner
{
    private const ROLE_BIT = ['student' => 1, 'teacher' => 2, 'assistant' => 4];

    public function __construct(
        private readonly CsvReader $reader = new CsvReader(),
        private readonly RowValidator $validator = new RowValidator(),
        private readonly int $chunkSize = 1000,
    ) {
    }

    /**
     * @return \Generator<int, ClassifiedRow>
     * @throws ImportInputException
     */
    public function plan(string $path, ExistingEnrolments $existing): \Generator
    {
        // Pass 1: which roles does each (email, course) appear with? Needed because a role conflict
        // marks EVERY row of the group, including rows that came before the conflicting one.
        $roleMasks = [];
        foreach ($this->reader->rows($path) as $raw) {
            $record = $this->validator->validate($raw)->record;
            if ($record !== null) {
                $k = md5($record->key(), true);
                $roleMasks[$k] = ($roleMasks[$k] ?? 0) | self::ROLE_BIT[$record->role];
            }
        }

        // Pass 2: classify in file order.
        $firstSeen = [];
        $chunk = [];
        foreach ($this->reader->rows($path) as $raw) {
            $result = $this->validator->validate($raw);
            $record = $result->record;

            if ($record === null) {
                $primary = $result->primaryProblem();
                $chunk[] = new ClassifiedRow(
                    $raw->line,
                    Action::Skip,
                    $primary?->reason() ?? Reason::MissingField,
                    null,
                    $result->problems,
                    $primary?->code,
                );
            } else {
                $k = md5($record->key(), true);
                $mask = $roleMasks[$k];
                if (($mask & ($mask - 1)) !== 0) {
                    $chunk[] = new ClassifiedRow($raw->line, Action::Conflict, Reason::RoleConflictInFile, $record);
                } elseif (isset($firstSeen[$k])) {
                    $reason = $record->sourceUpdatedAt < $firstSeen[$k] ? Reason::StaleSource : Reason::DuplicateInFile;
                    $chunk[] = new ClassifiedRow($raw->line, Action::Skip, $reason, $record, [], 'in_file');
                } else {
                    $firstSeen[$k] = $record->sourceUpdatedAt;
                    $chunk[] = new ClassifiedRow($raw->line, Action::Create, Reason::Ok, $record);
                }
            }

            if (count($chunk) >= $this->chunkSize) {
                foreach ($this->resolveAgainstStore($chunk, $existing) as $row) {
                    yield $row;
                }
                $chunk = [];
            }
        }
        foreach ($this->resolveAgainstStore($chunk, $existing) as $row) {
            yield $row;
        }
    }

    /**
     * Rows still marked Create are compared with what is stored (one lookup per chunk, no N+1).
     *
     * @param list<ClassifiedRow> $chunk
     * @return list<ClassifiedRow>
     */
    private function resolveAgainstStore(array $chunk, ExistingEnrolments $existing): array
    {
        $keys = [];
        foreach ($chunk as $row) {
            if ($row->action === Action::Create && $row->record !== null) {
                $keys[] = $row->record->key();
            }
        }
        if ($keys === []) {
            return $chunk;
        }

        $stored = $existing->findByKeys($keys);
        foreach ($chunk as $i => $row) {
            if ($row->action !== Action::Create || $row->record === null || !isset($stored[$row->record->key()])) {
                continue;
            }
            $old = $stored[$row->record->key()];
            $new = $row->record;
            if ($new->sourceUpdatedAt < $old->sourceUpdatedAt) {
                $chunk[$i] = $row->with(Action::Skip, Reason::StaleSource, 'stale_vs_db');
                continue;
            }
            $changes = $new->diff($old);
            $chunk[$i] = $changes === []
                ? $row->with(Action::Unchanged, Reason::Ok)
                : $row->with(Action::Update, Reason::Ok, null, $changes);
        }

        return $chunk;
    }
}
