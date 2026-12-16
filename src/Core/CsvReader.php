<?php

declare(strict_types=1);

namespace EnrolmentSync\Core;

final class CsvReader
{
    public const REQUIRED_COLUMNS = [
        'email', 'first_name', 'last_name', 'course_code', 'role',
        'starts_at', 'ends_at', 'status', 'source_updated_at',
    ];

    /**
     * Streams data rows; memory use does not depend on file size. Line numbers are 1-based, header excluded.
     * Blank lines are ignored and do not consume a line number. Unknown columns are ignored.
     *
     * @return \Generator<int, RawRow>
     * @throws ImportInputException
     */
    public function rows(string $path): \Generator
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new ImportInputException('The CSV file does not exist or cannot be read.');
        }
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new ImportInputException('The CSV file could not be opened.');
        }

        try {
            $columns = $this->readHeader($handle);
            $line = 0;
            while (($cells = fgetcsv($handle, 0, ',', '"', '')) !== false) {
                if ($cells === [null]) {
                    continue;
                }
                $line++;
                $fields = [];
                foreach ($columns as $name => $position) {
                    $fields[$name] = $cells[$position] ?? null;
                }
                yield new RawRow($line, $fields);
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param resource $handle
     * @return array<string, int> column name => position
     */
    private function readHeader($handle): array
    {
        $header = fgetcsv($handle, 0, ',', '"', '');
        if ($header === false || $header === [null]) {
            throw new ImportInputException('The CSV file is empty: a header row is required.');
        }

        $columns = [];
        foreach ($header as $position => $cell) {
            $name = mb_strtolower(Normalizer::clean(preg_replace('/^\xEF\xBB\xBF/', '', (string) $cell) ?? ''));
            if (in_array($name, self::REQUIRED_COLUMNS, true) && !isset($columns[$name])) {
                $columns[$name] = $position;
            }
        }

        $missing = array_values(array_diff(self::REQUIRED_COLUMNS, array_keys($columns)));
        if ($missing !== []) {
            throw new ImportInputException('The CSV header is missing required column(s): ' . implode(', ', $missing) . '.');
        }

        return $columns;
    }
}
