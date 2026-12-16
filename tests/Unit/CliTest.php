<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Cli\Application;
use EnrolmentSync\Core\Action;
use EnrolmentSync\Core\ClassifiedRow;
use EnrolmentSync\Core\EmptyExistingEnrolments;
use EnrolmentSync\Core\ImportSummary;
use EnrolmentSync\Core\Reason;
use EnrolmentSync\Infrastructure\JsonLogger;
use EnrolmentSync\Tests\Support\TempCsv;
use PHPUnit\Framework\TestCase;

final class CliTest extends TestCase
{
    private int $schemaCalls = 0;
    /** @var list<string> */
    private array $applied = [];

    /** @param list<string> $args @return array{int, string, string} */
    private function cli(array $args, ?string $logPath = null): array
    {
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        $app = new Application(
            $out,
            $err,
            static fn () => new EmptyExistingEnrolments(),
            function (): void {
                $this->schemaCalls++;
            },
            function (string $file): ImportSummary {
                $this->applied[] = $file;
                $s = new ImportSummary();
                foreach ([[Action::Create, Reason::Ok], [Action::Skip, Reason::BadDate]] as [$a, $r]) {
                    $s->add(new ClassifiedRow(1, $a, $r));
                }

                return $s;
            },
            new JsonLogger($logPath),
        );
        $code = $app->run($args);
        rewind($out);
        rewind($err);

        return [$code, (string) stream_get_contents($out), (string) stream_get_contents($err)];
    }

    private function sample(): string
    {
        return __DIR__ . '/../fixtures/sample.csv';
    }

    public function testJsonDryRunPrintsExactlyTheContractAndNothingElse(): void
    {
        [$code, $out, $err] = $this->cli(['import', '--file', $this->sample(), '--dry-run', '--format=json']);
        self::assertSame(0, $code);
        self::assertSame('', $err);
        self::assertStringStartsWith('{"rows":[{"line":1,"action":"create","reason":"ok"},', $out);
        $decoded = json_decode($out, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['rows'], array_keys($decoded));
        self::assertCount(36, $decoded['rows']);
        foreach ($decoded['rows'] as $row) {
            self::assertSame(['line', 'action', 'reason'], array_keys($row));
        }
        self::assertSame(['line' => 5, 'action' => 'skip', 'reason' => 'invalid_email'], $decoded['rows'][4]);
    }

    public function testFormatAcceptsSpaceAndEqualsSyntaxAndAnyOptionOrder(): void
    {
        [, $a] = $this->cli(['import', '--dry-run', '--format', 'json', '--file', $this->sample()]);
        [, $b] = $this->cli(['import', '--file=' . $this->sample(), '--format=json', '--dry-run']);
        self::assertSame($a, $b);
    }

    public function testJsonOutputForAFileWithNoDataRowsIsStillValid(): void
    {
        [$code, $out] = $this->cli(['import', '--file', TempCsv::write(TempCsv::HEADER . "\n"), '--dry-run', '--format=json']);
        self::assertSame(0, $code);
        self::assertSame(['rows' => []], json_decode($out, true));
    }

    public function testTextOutputShowsRowsAndSummary(): void
    {
        [$code, $out] = $this->cli(['import', '--file', $this->sample(), '--dry-run']);
        self::assertSame(0, $code);
        self::assertStringContainsString("is not a valid email address", $out);
        self::assertStringContainsString('36 row(s): create 32, update 0, unchanged 0, skip 2, conflict 2', $out);
    }

    public function testInvalidArgumentsExitWithTwoAndPrintNothingOnStdout(): void
    {
        $cases = [
            [],
            ['bogus'],
            ['import', '--dry-run'],
            ['import', '--file'],
            ['import', '--file', '--dry-run'],
            ['import', '--file='],
            ['import', '--file', 'x.csv', '--format=xml'],
            ['import', '--file', 'x.csv', '--nope'],
            ['import', 'stray.csv'],
            ['create-schema', 'extra'],
        ];
        foreach ($cases as $args) {
            [$code, $out, $err] = $this->cli($args);
            self::assertSame(2, $code, json_encode($args));
            self::assertSame('', $out, json_encode($args));
            self::assertStringContainsString('Usage:', $err);
        }
        self::assertSame(0, $this->schemaCalls);
    }

    public function testMissingFileAndBadHeaderFailWithExitOneAndNoStdout(): void
    {
        [$code, $out, $err] = $this->cli(['import', '--file', '/nonexistent/x.csv', '--dry-run', '--format=json']);
        self::assertSame([1, ''], [$code, $out]);
        self::assertStringContainsString('does not exist', $err);

        [$code, $out, $err] = $this->cli(['import', '--file', TempCsv::write("email,role\n"), '--dry-run', '--format=json']);
        self::assertSame([1, ''], [$code, $out]);
        self::assertStringContainsString('missing required column', $err);
    }

    public function testCreateSchemaDelegatesToTheInstaller(): void
    {
        [$code, $out] = $this->cli(['create-schema']);
        self::assertSame([0, 1], [$code, $this->schemaCalls]);
        self::assertStringContainsString('up to date', $out);
    }

    public function testImportLogEntriesAreJsonAndCarryTheBatchKey(): void
    {
        $log = TempCsv::write('');
        $this->cli(['import', '--file', $this->sample(), '--dry-run', '--format=json'], $log);
        $lines = array_filter(explode("\n", (string) file_get_contents($log)));
        self::assertNotEmpty($lines);
        foreach ($lines as $line) {
            $entry = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            self::assertArrayHasKey('batch_origin', $entry);
            self::assertArrayHasKey('event', $entry);
        }
    }

    public function testDryRunNeverAppliesButWithoutItTheImportIsApplied(): void
    {
        $this->cli(['import', '--file', $this->sample(), '--dry-run']);
        self::assertSame([], $this->applied);

        [$code, $out] = $this->cli(['import', '--file', $this->sample()]);
        self::assertSame([0, [$this->sample()]], [$code, $this->applied === [] ? [] : $this->applied]);
        self::assertStringContainsString('Import applied. 2 row(s): create 1, update 0, unchanged 0, skip 1, conflict 0', $out);
    }

    public function testApplyJsonReportsASummaryObject(): void
    {
        [, $out] = $this->cli(['import', '--file', $this->sample(), '--format=json']);
        self::assertSame(['summary' => ['total' => 2, 'create' => 1, 'update' => 0, 'unchanged' => 0, 'skip' => 1, 'conflict' => 0]], json_decode($out, true));
    }
}
