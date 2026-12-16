<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Core\EnrolmentRecord;
use EnrolmentSync\Infrastructure\JsonLogger;
use EnrolmentSync\Infrastructure\PostgresExistingEnrolments;
use EnrolmentSync\Infrastructure\SchemaInstaller;
use EnrolmentSync\Tests\Support\TestDatabase;
use PHPUnit\Framework\TestCase;

final class SchemaAndLookupTest extends TestCase
{
    private ?TestDatabase $db = null;

    protected function setUp(): void
    {
        $this->db = TestDatabase::create();
        if ($this->db === null) {
            self::markTestSkipped('No database configured (set DB_HOST, DB_NAME, DB_USER, DB_PASSWORD).');
        }
    }

    protected function tearDown(): void
    {
        $this->db?->drop();
    }

    private function install(): \PDO
    {
        $pdo = $this->db->pdo();
        (new SchemaInstaller($pdo, new JsonLogger(null)))->install();

        return $pdo;
    }

    private function lookup(\PDO $pdo): PostgresExistingEnrolments
    {
        return new PostgresExistingEnrolments(static fn () => $pdo, new JsonLogger(null));
    }

    public function testSchemaInstallIsIdempotent(): void
    {
        $pdo = $this->install();
        (new SchemaInstaller($pdo, new JsonLogger(null)))->install();
        self::assertSame(1, (int) $pdo->query("SELECT count(*) FROM information_schema.tables WHERE table_name = 'enrolments'")->fetchColumn());
    }

    public function testDatabaseRejectsRowsThatBreakTheInvariants(): void
    {
        $pdo = $this->install();
        $insert = $pdo->prepare("INSERT INTO enrolments (email, course_code, role, first_name, last_name, starts_at, ends_at, status, source_updated_at)
            VALUES (:e, :c, :r, 'A', 'B', :s, :n, :st, now())");
        $base = ['e' => 'a@x.com', 'c' => 'CS1', 'r' => 'student', 's' => '2026-01-01', 'n' => '2026-02-01', 'st' => 'active'];
        $insert->execute($base);

        foreach ([
            ['e' => 'a@x.com'], // duplicate identity
            ['e' => 'B@x.com', 'c' => 'CS1'], // not normalised
            ['e' => 'c@x.com', 'r' => 'janitor'],
            ['e' => 'd@x.com', 'st' => 'deleted'],
            ['e' => 'e@x.com', 'n' => '2025-01-01'], // ends before start
        ] as $bad) {
            try {
                $insert->execute($bad + $base);
                self::fail('constraint should have rejected ' . json_encode($bad));
            } catch (\PDOException $e) {
                self::assertSame('23', substr((string) $e->getCode(), 0, 2), json_encode($bad));
            }
        }
    }

    public function testLookupWithoutSchemaBehavesLikeAnEmptyDatabase(): void
    {
        self::assertSame([], $this->lookup($this->db->pdo())->findByKeys(["a@x.com\0CS1"]));
    }

    public function testLookupReturnsStoredRecordsWithUtcEpochs(): void
    {
        $pdo = $this->install();
        $pdo->exec("INSERT INTO enrolments (email, course_code, role, first_name, last_name, starts_at, ends_at, status, source_updated_at)
            VALUES ('a@x.com', 'CS1', 'teacher', 'Ann', 'Lee', '2026-03-10T20:00:00Z', '2026-06-30T05:00:00Z', 'suspended', '2026-03-01T00:00:00Z')");

        $found = $this->lookup($pdo)->findByKeys(["a@x.com\0CS1", "a@x.com\0CS2", "zz@x.com\0CS1"]);

        self::assertSame(["a@x.com\0CS1"], array_keys($found));
        $r = $found["a@x.com\0CS1"];
        self::assertInstanceOf(EnrolmentRecord::class, $r);
        self::assertSame(['teacher', 'Ann', 'Lee', 'suspended'], [$r->role, $r->firstName, $r->lastName, $r->status]);
        self::assertSame('2026-03-10T20:00:00Z', gmdate('Y-m-d\TH:i:s\Z', $r->startsAt));
    }

    public function testLookupHandlesAwkwardCharactersInKeys(): void
    {
        $pdo = $this->install();
        $email = "o'brien+tag\"q@example.com";
        $pdo->prepare("INSERT INTO enrolments (email, course_code, role, first_name, last_name, starts_at, ends_at, status, source_updated_at)
            VALUES (?, 'CS1', 'student', 'A', 'B', now(), now(), 'active', now())")->execute([$email]);
        self::assertCount(1, $this->lookup($pdo)->findByKeys([$email . "\0CS1"]));
    }
}
