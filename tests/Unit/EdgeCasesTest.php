<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Cli\Application;
use EnrolmentSync\Core\ClassifiedRow;
use EnrolmentSync\Core\CsvReader;
use EnrolmentSync\Core\EmptyExistingEnrolments;
use EnrolmentSync\Core\ImportInputException;
use EnrolmentSync\Core\ImportPlanner;
use EnrolmentSync\Core\ImportSummary;
use EnrolmentSync\Core\LocalTime;
use EnrolmentSync\Core\Normalizer;
use EnrolmentSync\Infrastructure\JsonLogger;
use EnrolmentSync\Tests\Support\TempCsv;
use PHPUnit\Framework\TestCase;

/** Cases the brief does not spell out: daylight saving, file formats, encodings and messy rows. */
final class EdgeCasesTest extends TestCase
{
    private function utc(string $local): ?string
    {
        $e = (new LocalTime())->toUtcEpoch($local);

        return $e === null ? null : gmdate('Y-m-d\TH:i:s\Z', $e);
    }

    /** @return list<string> */
    private function plan(string $path): array
    {
        return array_map(
            static fn (ClassifiedRow $r) => "{$r->line}:{$r->action->value}:{$r->reason->value}",
            iterator_to_array((new ImportPlanner())->plan($path, new EmptyExistingEnrolments()), false),
        );
    }

    /** @param list<string> $cells */
    private function line(array $cells, string $delimiter): string
    {
        return implode($delimiter, $cells);
    }

    // ----- Daylight saving (Pacific/Auckland) -----

    public function testTimeSkippedWhenClocksGoForwardIsRejected(): void
    {
        self::assertNull($this->utc('2026-09-27T02:30:00'));
        self::assertSame('2026-09-26T13:59:59Z', $this->utc('2026-09-27T01:59:59'));
        self::assertSame('2026-09-26T14:00:00Z', $this->utc('2026-09-27T03:00:00'));
    }

    public function testTimeRepeatedWhenClocksGoBackUsesTheFirstOccurrence(): void
    {
        self::assertSame('2027-04-03T12:59:59Z', $this->utc('2027-04-04T01:59:59'));
        self::assertSame('2027-04-03T13:00:00Z', $this->utc('2027-04-04T02:00:00'));
        self::assertSame('2027-04-03T13:30:00Z', $this->utc('2027-04-04T02:30:00'));
        self::assertSame('2027-04-03T15:00:00Z', $this->utc('2027-04-04T03:00:00'));
    }

    public function testLeapDaysAndYearEnd(): void
    {
        self::assertSame('2028-02-28T23:00:00Z', $this->utc('2028-02-29T12:00:00'));
        self::assertNull($this->utc('2027-02-29T12:00:00'));
        self::assertSame('2026-12-31T10:59:59Z', $this->utc('2026-12-31T23:59:59'));
    }

    public function testSurroundingWhitespaceInDatesIsTolerated(): void
    {
        self::assertSame($this->utc('2026-03-11T09:00:00'), $this->utc(" 2026-03-11T09:00:00\u{00A0}"));
    }

    // ----- File formats -----

    public function testSemicolonTabAndPipeDelimitersAreDetected(): void
    {
        foreach ([';', "\t", '|'] as $d) {
            $header = str_replace(',', $d, TempCsv::HEADER);
            $row = $this->line(['a@x.com', 'Ann', 'Lee', 'CS1', 'student', '2026-03-01T09:00:00', '2026-04-01T09:00:00', 'active', '2026-03-01T09:00:00'], $d);
            self::assertSame(['1:create:ok'], $this->plan(TempCsv::write($header . "\n" . $row . "\n")), json_encode($d));
        }
    }

    public function testCommaInsideAQuotedCellWithASemicolonDelimiter(): void
    {
        $header = str_replace(',', ';', TempCsv::HEADER);
        $row = 'a@x.com;Ann;"Lee, Jr";CS1;student;2026-03-01T09:00:00;2026-04-01T09:00:00;active;2026-03-01T09:00:00';
        $rows = iterator_to_array((new CsvReader())->rows(TempCsv::write($header . "\n" . $row . "\n")), false);
        self::assertSame('Lee, Jr', $rows[0]->fields['last_name']);
    }

    public function testBomBeforeAQuotedHeaderIsHandled(): void
    {
        $quoted = '"' . str_replace(',', '","', TempCsv::HEADER) . '"';
        $path = TempCsv::write("\xEF\xBB\xBF" . $quoted . "\n" . TempCsv::row() . "\n");
        self::assertSame(['1:create:ok'], $this->plan($path));
    }

    public function testUtf16FilesAreRefusedWithAHelpfulMessage(): void
    {
        $path = TempCsv::write("\xFF\xFE" . mb_convert_encoding(TempCsv::HEADER . "\n", 'UTF-16LE', 'UTF-8'));
        $this->expectException(ImportInputException::class);
        $this->expectExceptionMessage('UTF-16');
        iterator_to_array((new CsvReader())->rows($path));
    }

    public function testWindows1252FilesKeepTheirAccents(): void
    {
        $path = TempCsv::write(TempCsv::HEADER . "\n" . "a@x.com,Jos\xE9,Mu\xF1oz,CS1,student,2026-03-01T09:00:00,2026-04-01T09:00:00,active,2026-03-01T09:00:00\n");
        $record = iterator_to_array((new ImportPlanner())->plan($path, new EmptyExistingEnrolments()), false)[0]->record;
        self::assertSame(['José', 'Muñoz'], [$record?->firstName, $record?->lastName]);
    }

    public function testRowsWithoutContentAreIgnoredAndNotNumbered(): void
    {
        $path = TempCsv::write(TempCsv::HEADER . "\n" . TempCsv::row('a@x.com') . "\n,,,,,,,,\n   \n" . TempCsv::row('b@x.com') . "\n");
        self::assertSame(['1:create:ok', '2:create:ok'], $this->plan($path));
    }

    public function testLastRowWithoutNewlineAndMixedLineEndings(): void
    {
        $path = TempCsv::write(TempCsv::HEADER . "\r\n" . TempCsv::row('a@x.com') . "\n" . TempCsv::row('b@x.com') . "\r\n" . TempCsv::row('c@x.com'));
        self::assertSame(['1:create:ok', '2:create:ok', '3:create:ok'], $this->plan($path));
    }

    public function testExtraCellsAtTheEndOfARowAreIgnored(): void
    {
        $path = TempCsv::write(TempCsv::HEADER . "\n" . TempCsv::row('a@x.com') . ",surprise,more\n");
        self::assertSame(['1:create:ok'], $this->plan($path));
    }

    // ----- Messy values -----

    public function testEqualTimestampsOnADuplicateAreADuplicateNotStale(): void
    {
        $path = TempCsv::rows([TempCsv::row(updated: '2026-03-05T10:00:00'), TempCsv::row(updated: '2026-03-05T10:00:00')]);
        self::assertSame(['1:create:ok', '2:skip:duplicate_in_file'], $this->plan($path));
    }

    public function testEmailAndCourseCaseDoNotHideDuplicates(): void
    {
        $path = TempCsv::rows([TempCsv::row('A@X.com', 'cs101'), TempCsv::row(' a@x.com ', 'CS101')]);
        self::assertSame(['1:create:ok', '2:skip:duplicate_in_file'], $this->plan($path));
    }

    public function testPlusTagsAreDifferentPeople(): void
    {
        $path = TempCsv::rows([TempCsv::row('user+a@x.com'), TempCsv::row('user+b@x.com')]);
        self::assertSame(['1:create:ok', '2:create:ok'], $this->plan($path));
    }

    public function testAccentedNamesAreCasedCorrectly(): void
    {
        self::assertSame('Élodie Özkan', Normalizer::name('élodie ÖZKAN'));
    }

    public function testOverlongEmailsAreInvalid(): void
    {
        $path = TempCsv::rows([TempCsv::row(str_repeat('a', 250) . '@x.com')]);
        self::assertSame(['1:skip:invalid_email'], $this->plan($path));
    }

    // ----- CLI -----

    public function testPointingTheCliAtADirectoryFailsCleanly(): void
    {
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        $app = new Application($out, $err, static fn () => new EmptyExistingEnrolments(), static function (): void {
        }, static fn (string $f) => new ImportSummary(), new JsonLogger(null));

        $code = $app->run(['import', '--file', sys_get_temp_dir(), '--dry-run', '--format=json']);
        rewind($out);
        rewind($err);

        self::assertSame([1, ''], [$code, (string) stream_get_contents($out)]);
        self::assertStringContainsString('does not exist or cannot be read', (string) stream_get_contents($err));
    }
}
