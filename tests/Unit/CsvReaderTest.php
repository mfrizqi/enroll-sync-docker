<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Core\CsvReader;
use EnrolmentSync\Core\ImportInputException;
use EnrolmentSync\Tests\Support\TempCsv;
use PHPUnit\Framework\TestCase;

final class CsvReaderTest extends TestCase
{
    /** @return list<\EnrolmentSync\Core\RawRow> */
    private function read(string $path): array
    {
        return iterator_to_array((new CsvReader())->rows($path), false);
    }

    public function testLineNumbersStartAtOneAndExcludeTheHeader(): void
    {
        $rows = $this->read(TempCsv::rows([TempCsv::row('a@x.com'), TempCsv::row('b@x.com')]));
        self::assertSame([1, 2], array_map(static fn ($r) => $r->line, $rows));
        self::assertSame('b@x.com', $rows[1]->fields['email']);
    }

    public function testBomCrlfAndHeaderCaseAreTolerated(): void
    {
        $csv = "\xEF\xBB\xBF" . strtoupper(TempCsv::HEADER) . "\r\n" . TempCsv::row('a@x.com') . "\r\n";
        $rows = $this->read(TempCsv::write($csv));
        self::assertCount(1, $rows);
        self::assertSame('2026-03-01T10:00:00', $rows[0]->fields['source_updated_at']);
    }

    public function testUnknownColumnsAreIgnoredAndColumnOrderDoesNotMatter(): void
    {
        $csv = "notes,role,email,first_name,last_name,course_code,starts_at,ends_at,status,source_updated_at\n"
            . "hello,teacher,a@x.com,A,B,CS1,2026-03-01T09:00:00,2026-04-01T09:00:00,active,2026-03-01T09:00:00\n";
        $rows = $this->read(TempCsv::write($csv));
        self::assertSame('teacher', $rows[0]->fields['role']);
        self::assertArrayNotHasKey('notes', $rows[0]->fields);
    }

    public function testBlankLinesAreIgnoredAndDoNotConsumeLineNumbers(): void
    {
        $rows = $this->read(TempCsv::write(TempCsv::HEADER . "\n\n" . TempCsv::row('a@x.com') . "\n\n" . TempCsv::row('b@x.com') . "\n"));
        self::assertSame([1, 2], array_map(static fn ($r) => $r->line, $rows));
    }

    public function testShortRowsYieldNullFieldsInsteadOfFailing(): void
    {
        $rows = $this->read(TempCsv::write(TempCsv::HEADER . "\na@x.com,Ann\n"));
        self::assertNull($rows[0]->fields['source_updated_at']);
    }

    public function testQuotedFieldsWithCommasAndNewlines(): void
    {
        $csv = TempCsv::HEADER . "\n" . 'a@x.com,"Smith, Jr","Lee' . "\n" . 'Ann",CS1,student,2026-03-01T09:00:00,2026-04-01T09:00:00,active,2026-03-01T09:00:00' . "\n" . TempCsv::row('b@x.com') . "\n";
        $rows = $this->read(TempCsv::write($csv));
        self::assertSame("Lee\nAnn", $rows[0]->fields['last_name']);
        self::assertSame(2, $rows[1]->line);
    }

    public function testMissingColumnsAreNamed(): void
    {
        $this->expectException(ImportInputException::class);
        $this->expectExceptionMessage('status, source_updated_at');
        $this->read(TempCsv::write("email,first_name,last_name,course_code,role,starts_at,ends_at\n"));
    }

    public function testMissingAndEmptyFilesFailCleanly(): void
    {
        foreach (['/nonexistent/file.csv', TempCsv::write('')] as $path) {
            try {
                $this->read($path);
                self::fail('expected exception');
            } catch (ImportInputException $e) {
                self::assertStringNotContainsString('/nonexistent', $e->getMessage());
            }
        }
    }
}
