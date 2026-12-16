<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Core\ImportPlanner;
use EnrolmentSync\Infrastructure\DatabaseException;
use EnrolmentSync\Infrastructure\ImportApplier;
use EnrolmentSync\Infrastructure\JsonLogger;
use EnrolmentSync\Infrastructure\SchemaInstaller;
use EnrolmentSync\Tests\Support\TempCsv;
use EnrolmentSync\Tests\Support\TestDatabase;
use PHPUnit\Framework\TestCase;

/** Written to run against a throw-away database. NOT yet executed in the authoring sandbox. */
final class ImportApplierTest extends TestCase
{
    private ?TestDatabase $db = null;
    private \PDO $pdo;

    protected function setUp(): void
    {
        $this->db = TestDatabase::create();
        if ($this->db === null) {
            self::markTestSkipped('No database configured (set DB_HOST, DB_NAME, DB_USER, DB_PASSWORD).');
        }
        $this->pdo = $this->db->pdo();
        (new SchemaInstaller($this->pdo, new JsonLogger(null)))->install();
    }

    protected function tearDown(): void
    {
        $this->db?->drop();
    }

    private function apply(string $path, int $batch = 1000): \EnrolmentSync\Core\ImportSummary
    {
        return (new ImportApplier($this->pdo, new JsonLogger(null), new ImportPlanner(), $batch))->apply($path);
    }

    private function fetch(string $email = 'a@example.com'): array|false
    {
        $s = $this->pdo->prepare("SELECT *, to_char(starts_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS') AS starts_utc FROM enrolments WHERE email = ?");
        $s->execute([$email]);

        return $s->fetch();
    }

    public function testCreatesRowsNormalisedAndInUtc(): void
    {
        $summary = $this->apply(TempCsv::rows([TempCsv::row('A@Example.com ', first: 'AROHA', last: "o'brien", start: '2026-03-11T09:00:00')]));
        self::assertSame(1, $summary->toArray()['create']);
        $row = $this->fetch();
        self::assertSame(['Aroha', "O'Brien", '2026-03-10T20:00:00'], [$row['first_name'], $row['last_name'], $row['starts_utc']]);
    }

    public function testReimportingTheSameFileChangesNothing(): void
    {
        $file = TempCsv::rows([TempCsv::row('a@example.com'), TempCsv::row('b@example.com')]);
        $this->apply($file);
        $before = $this->pdo->query('SELECT id, updated_at FROM enrolments ORDER BY id')->fetchAll();

        $second = $this->apply($file)->toArray();

        self::assertSame([0, 0, 2], [$second['create'], $second['update'], $second['unchanged']]);
        self::assertSame($before, $this->pdo->query('SELECT id, updated_at FROM enrolments ORDER BY id')->fetchAll());
    }

    public function testOlderFileNeverOverwritesNewerStoredData(): void
    {
        $this->apply(TempCsv::rows([TempCsv::row(updated: '2026-03-05T10:00:00', status: 'suspended')]));
        $summary = $this->apply(TempCsv::rows([TempCsv::row(updated: '2026-03-01T10:00:00', status: 'active')]));

        self::assertSame(1, $summary->toArray()['skip']);
        self::assertSame('suspended', $this->fetch()['status']);
    }

    public function testNewerFileUpdatesStoredData(): void
    {
        $this->apply(TempCsv::rows([TempCsv::row(updated: '2026-03-01T10:00:00', status: 'active')]));
        $summary = $this->apply(TempCsv::rows([TempCsv::row(updated: '2026-03-05T10:00:00', status: 'suspended')]));

        self::assertSame(1, $summary->toArray()['update']);
        self::assertSame('suspended', $this->fetch()['status']);
    }

    public function testFailureMidwayRollsBackEverything(): void
    {
        $this->pdo->exec("CREATE FUNCTION boom() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN
            IF NEW.email = 'boom@example.com' THEN RAISE EXCEPTION 'boom'; END IF; RETURN NEW; END \$\$");
        $this->pdo->exec('CREATE TRIGGER boom BEFORE INSERT ON enrolments FOR EACH ROW EXECUTE FUNCTION boom()');

        $file = TempCsv::rows([TempCsv::row('a@example.com'), TempCsv::row('b@example.com'), TempCsv::row('boom@example.com')]);
        try {
            $this->apply($file, 1); // batch size 1: the first two batches are already written when the third fails
            self::fail('expected the import to fail');
        } catch (DatabaseException $e) {
            self::assertStringContainsString('rolled back', $e->getMessage());
            self::assertStringNotContainsString('boom', $e->getMessage());
        }
        self::assertSame(0, (int) $this->pdo->query('SELECT count(*) FROM enrolments')->fetchColumn());
        self::assertFalse($this->pdo->inTransaction());
    }

    public function testRowsThatAreSkippedOrConflictingAreNeverWritten(): void
    {
        $this->apply(TempCsv::rows([
            TempCsv::row('bad-email'),
            TempCsv::row('c@example.com', role: 'student'),
            TempCsv::row('c@example.com', role: 'teacher'),
            TempCsv::row('ok@example.com'),
        ]));
        self::assertSame(['ok@example.com'], $this->pdo->query('SELECT email FROM enrolments')->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testTwoImportsRunningAtTheSameTimeLeaveConsistentData(): void
    {
        $file = __DIR__ . '/../fixtures/sample.csv';
        $env = [
            'DB_HOST' => $this->db->config->dbHost, 'DB_PORT' => (string) $this->db->config->dbPort,
            'DB_NAME' => $this->db->name, 'DB_USER' => $this->db->config->dbUser,
            'DB_PASSWORD' => $this->db->config->dbPassword, 'LOG_PATH' => '',
        ] + array_map('strval', getenv());

        $procs = [];
        for ($i = 0; $i < 2; $i++) {
            $procs[] = proc_open([PHP_BINARY, __DIR__ . '/../../bin/sync', 'import', '--file', $file, '--format=json'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
            $pipesAll[] = $pipes;
        }
        $codes = [];
        foreach ($procs as $i => $p) {
            stream_get_contents($pipesAll[$i][1]);
            stream_get_contents($pipesAll[$i][2]);
            $codes[] = proc_close($p);
        }

        self::assertSame([0, 0], $codes);
        self::assertSame(32, (int) $this->pdo->query('SELECT count(*) FROM enrolments')->fetchColumn());
        self::assertSame(32, (int) $this->pdo->query('SELECT count(DISTINCT (email, course_code)) FROM enrolments')->fetchColumn());
    }
}
