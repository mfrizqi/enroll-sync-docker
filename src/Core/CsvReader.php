<?php

declare(strict_types=1);

namespace EnrolmentSync\Core;

final class CsvReader
{
    public const REQUIRED_COLUMNS = [
        'email', 'first_name', 'last_name', 'course_code', 'role',
        'starts_at', 'ends_at', 'status', 'source_updated_at',
    ];

    private const DELIMITERS = [',', ';', "\t", '|'];

    /**
     * Streams data rows; memory use does not depend on file size. Line numbers are 1-based, header excluded.
     * Rows with no content at all (blank lines, or only delimiters and spaces) are ignored and do not consume a
     * line number. Unknown columns are ignored. The delimiter is detected from the header line.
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
            $delimiter = $this->prepare($handle);
            $columns = $this->readHeader($handle, $delimiter);
            $line = 0;
            while (($cells = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
                if ($this->isBlank($cells)) {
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
     * Skips a UTF-8 BOM, rejects UTF-16, and picks the delimiter that appears most in the header line.
     * Leaves the stream positioned at the start of the header.
     *
     * @param resource $handle
     */
    private function prepare($handle): string
    {
        $head = (string) fread($handle, 3);
        if (str_starts_with($head, "\xFF\xFE") || str_starts_with($head, "\xFE\xFF")) {
            throw new ImportInputException('The file looks like UTF-16. Save it as a UTF-8 CSV and try again.');
        }
        $start = $head === "\xEF\xBB\xBF" ? 3 : 0;

        fseek($handle, $start);
        $line = (string) fgets($handle);
        fseek($handle, $start);

        $best = ',';
        $bestCount = 0;
        foreach (self::DELIMITERS as $d) {
            $count = substr_count($line, $d);
            if ($count > $bestCount) {
                $best = $d;
                $bestCount = $count;
            }
        }

        return $best;
    }

    /** @param list<?string> $cells */
    private function isBlank(array $cells): bool
    {
        foreach ($cells as $cell) {
            if ($cell !== null && trim($cell) !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * @param resource $handle
     * @return array<string, int> column name => position
     */
    private function readHeader($handle, string $delimiter): array
    {
        $header = fgetcsv($handle, 0, $delimiter, '"', '');
        if ($header === false || $header === [null]) {
            throw new ImportInputException('The CSV file is empty: a header row is required.');
        }

        $columns = [];
        foreach ($header as $position => $cell) {
            $name = mb_strtolower(Normalizer::clean((string) $cell));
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
