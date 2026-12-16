<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Core\Action;
use EnrolmentSync\Core\ClassifiedRow;
use EnrolmentSync\Core\EmptyExistingEnrolments;
use EnrolmentSync\Core\EnrolmentRecord;
use EnrolmentSync\Core\ExistingEnrolments;
use EnrolmentSync\Core\ImportPlanner;
use EnrolmentSync\Core\Reason;
use EnrolmentSync\Tests\Support\InMemoryExisting;
use EnrolmentSync\Tests\Support\TempCsv;
use PHPUnit\Framework\TestCase;

final class ImportPlannerTest extends TestCase
{
    /** @return list<ClassifiedRow> */
    private function plan(string $path, ?ExistingEnrolments $existing = null, int $chunk = 1000): array
    {
        return iterator_to_array((new ImportPlanner(chunkSize: $chunk))->plan($path, $existing ?? new EmptyExistingEnrolments()), false);
    }

    /** @param list<ClassifiedRow> $rows @return list<string> */
    private function summary(array $rows): array
    {
        return array_map(static fn (ClassifiedRow $r) => "{$r->line}:{$r->action->value}:{$r->reason->value}", $rows);
    }

    private function stored(string $updated = '2026-03-01T10:00:00', string $role = 'student', string $status = 'active'): EnrolmentRecord
    {
        $rows = $this->plan(TempCsv::rows([TempCsv::row(updated: $updated, role: $role, status: $status)]));

        return $rows[0]->record ?? throw new \LogicException('fixture invalid');
    }

    public function testSampleFileAgainstEmptyDatabase(): void
    {
        $rows = $this->plan(__DIR__ . '/../fixtures/sample.csv');
        self::assertCount(36, $rows);
        $by = [];
        foreach ($rows as $r) {
            $by[$r->action->value . ':' . $r->reason->value][] = $r->line;
        }
        self::assertSame([5], $by['skip:invalid_email']);
        self::assertSame([10], $by['skip:missing_field']);
        self::assertSame([15, 16], $by['conflict:role_conflict_in_file']);
        self::assertCount(32, $by['create:ok']);
    }

    public function testRoleConflictMarksEveryRowOfTheGroupIncludingEarlierOnes(): void
    {
        $rows = $this->plan(TempCsv::rows([
            TempCsv::row('a@x.com', role: 'student'),
            TempCsv::row('A@X.com', role: 'teacher'),
            TempCsv::row('a@x.com', role: 'student'),
            TempCsv::row('b@x.com'),
        ]));
        self::assertSame(['1:conflict:role_conflict_in_file', '2:conflict:role_conflict_in_file', '3:conflict:role_conflict_in_file', '4:create:ok'], $this->summary($rows));
    }

    public function testDuplicateFirstOccurrenceWinsAndOlderLaterRowIsStale(): void
    {
        $rows = $this->plan(TempCsv::rows([
            TempCsv::row(updated: '2026-03-05T10:00:00'),
            TempCsv::row(updated: '2026-03-06T10:00:00'),
            TempCsv::row(updated: '2026-03-05T10:00:00'),
            TempCsv::row(updated: '2026-03-01T10:00:00'),
        ]));
        self::assertSame(['1:create:ok', '2:skip:duplicate_in_file', '3:skip:duplicate_in_file', '4:skip:stale_source'], $this->summary($rows));
    }

    public function testInvalidRowsTakePartInNoFileLevelChecks(): void
    {
        $rows = $this->plan(TempCsv::rows([
            TempCsv::row('a@x.com', role: 'student'),
            TempCsv::row('a@x.com', role: 'teacher', start: '2026-07-01T09:00:00', end: '2026-01-01T09:00:00'),
            TempCsv::row('a@x.com', role: 'student', start: 'garbage'),
        ]));
        self::assertSame(['1:create:ok', '2:skip:ends_before_start', '3:skip:bad_date'], $this->summary($rows));
    }

    public function testValidationProblemsAreListedForTheRejectsExport(): void
    {
        $rows = $this->plan(TempCsv::rows([TempCsv::row('bad', role: 'boss', last: '')]));
        self::assertSame(['missing_field', 'invalid_email', 'invalid_role'], array_map(static fn ($p) => $p->code, $rows[0]->problems));
        self::assertSame('missing_field', $rows[0]->detail);
    }

    public function testClassificationAgainstStoredData(): void
    {
        $same = $this->stored();
        $existing = (new InMemoryExisting())
            ->add($same)
            ->add(new EnrolmentRecord('new-role@x.com', 'CS101', 'student', 'Aroha', 'Smith', $same->startsAt, $same->endsAt, 'active', $same->sourceUpdatedAt))
            ->add(new EnrolmentRecord('newer@x.com', 'CS101', 'student', 'Aroha', 'Smith', $same->startsAt, $same->endsAt, 'active', $same->sourceUpdatedAt + 86400));
        $rows = $this->plan(TempCsv::rows([
            TempCsv::row('a@example.com'),
            TempCsv::row('new-role@x.com', role: 'teacher'),
            TempCsv::row('newer@x.com'),
            TempCsv::row('fresh@x.com'),
        ]), $existing);
        self::assertSame(['1:unchanged:ok', '2:update:ok', '3:skip:stale_source', '4:create:ok'], $this->summary($rows));
        self::assertSame(['role'], $rows[1]->changes);
        self::assertSame('stale_vs_db', $rows[2]->detail);
    }

    public function testEqualTimestampWithDifferentContentIsAnUpdate(): void
    {
        $existing = (new InMemoryExisting())->add($this->stored(status: 'active'));
        $rows = $this->plan(TempCsv::rows([TempCsv::row(status: 'suspended')]), $existing);
        self::assertSame(['1:update:ok'], $this->summary($rows));
        self::assertSame(['status'], $rows[0]->changes);
    }

    public function testStoreIsQueriedOncePerChunkNotPerRow(): void
    {
        $lines = [];
        for ($i = 1; $i <= 25; $i++) {
            $lines[] = TempCsv::row("u{$i}@x.com");
        }
        $existing = new InMemoryExisting();
        $this->plan(TempCsv::rows($lines), $existing, 10);
        self::assertSame(3, $existing->lookups);
    }

    public function testSkippedAndConflictingRowsAreNeverLookedUp(): void
    {
        $existing = new InMemoryExisting();
        $this->plan(TempCsv::rows([TempCsv::row('bad')]), $existing);
        self::assertSame(0, $existing->lookups);
    }

    public function testCliShapeContainsExactlyLineActionReason(): void
    {
        $rows = $this->plan(TempCsv::rows([TempCsv::row()]));
        self::assertSame(['line' => 1, 'action' => 'create', 'reason' => 'ok'], $rows[0]->toCli());
        self::assertSame('{"rows":[{"line":1,"action":"create","reason":"ok"}]}', json_encode(['rows' => [$rows[0]->toCli()]]));
    }
}
