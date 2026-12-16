<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Core\RawRow;
use EnrolmentSync\Core\Reason;
use EnrolmentSync\Core\RowValidator;
use PHPUnit\Framework\TestCase;

final class RowValidatorTest extends TestCase
{
    /** @param array<string, string> $override */
    private function validate(array $override = []): \EnrolmentSync\Core\ValidationResult
    {
        $fields = array_merge([
            'email' => 'A@Example.com ', 'first_name' => 'aroha', 'last_name' => "O'BRIEN", 'course_code' => 'cs101',
            'role' => 'Student', 'starts_at' => '2026-03-11T09:00:00', 'ends_at' => '2026-06-30T17:00:00',
            'status' => 'ACTIVE', 'source_updated_at' => '2026-03-01T10:00:00',
        ], $override);

        return (new RowValidator())->validate(new RawRow(1, $fields));
    }

    private function reasonOf(array $override): ?Reason
    {
        return $this->validate($override)->primaryProblem()?->reason();
    }

    public function testValidRowIsNormalisedAndConvertedToUtc(): void
    {
        $r = $this->validate()->record;
        self::assertNotNull($r);
        self::assertSame('a@example.com', $r->email);
        self::assertSame('Aroha', $r->firstName);
        self::assertSame("O'Brien", $r->lastName);
        self::assertSame('CS101', $r->courseCode);
        self::assertSame('student', $r->role);
        self::assertSame('active', $r->status);
        self::assertSame('2026-03-10T20:00:00Z', gmdate('Y-m-d\TH:i:s\Z', $r->startsAt));
    }

    public function testEveryRequiredFieldIsRequired(): void
    {
        foreach (['email', 'first_name', 'last_name', 'course_code', 'role', 'starts_at', 'ends_at', 'status', 'source_updated_at'] as $col) {
            self::assertSame(Reason::MissingField, $this->reasonOf([$col => '  ']), $col);
        }
    }

    public function testInvalidEmails(): void
    {
        foreach (['john@example.com@example.com', 'no-at-sign', 'a@b', 'a b@example.com', '@example.com', 'a@'] as $bad) {
            self::assertSame(Reason::InvalidEmail, $this->reasonOf(['email' => $bad]), $bad);
        }
    }

    public function testInvalidRoleAndStatusMapToMissingFieldWithFinerDetail(): void
    {
        $role = $this->validate(['role' => 'principal']);
        self::assertSame(Reason::MissingField, $role->primaryProblem()?->reason());
        self::assertSame('invalid_role', $role->primaryProblem()?->code);

        $status = $this->validate(['status' => 'deleted']);
        self::assertSame('invalid_status', $status->primaryProblem()?->code);
    }

    public function testEachRoleAndStatusIsAccepted(): void
    {
        foreach (['student', 'teacher', 'assistant'] as $role) {
            self::assertNotNull($this->validate(['role' => $role])->record, $role);
        }
        foreach (['active', 'suspended'] as $status) {
            self::assertNotNull($this->validate(['status' => $status])->record, $status);
        }
    }

    public function testBadDates(): void
    {
        foreach (['starts_at', 'ends_at', 'source_updated_at'] as $col) {
            self::assertSame(Reason::BadDate, $this->reasonOf([$col => '2026-02-30T09:00:00']), $col);
        }
    }

    public function testEndsBeforeStart(): void
    {
        self::assertSame(Reason::EndsBeforeStart, $this->reasonOf(['starts_at' => '2026-06-30T09:00:00', 'ends_at' => '2026-03-01T09:00:00']));
        self::assertNotNull($this->validate(['starts_at' => '2026-03-01T09:00:00', 'ends_at' => '2026-03-01T09:00:00'])->record, 'equal is allowed');
    }

    public function testAllProblemsAreReportedAndPrecedenceIsStable(): void
    {
        $r = $this->validate(['email' => 'bad', 'ends_at' => 'nope', 'last_name' => '']);
        self::assertCount(3, $r->problems);
        self::assertSame(Reason::MissingField, $r->primaryProblem()?->reason());
    }
}
