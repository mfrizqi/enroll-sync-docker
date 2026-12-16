<?php

declare(strict_types=1);

namespace EnrolmentSync\Core;

/** A normalised enrolment. Timestamps are UTC epoch seconds. Identity is (email, course_code). */
final readonly class EnrolmentRecord
{
    public function __construct(
        public string $email,
        public string $courseCode,
        public string $role,
        public string $firstName,
        public string $lastName,
        public int $startsAt,
        public int $endsAt,
        public string $status,
        public int $sourceUpdatedAt,
    ) {
    }

    public function key(): string
    {
        return $this->email . "\0" . $this->courseCode;
    }

    /** @return list<string> names of the fields whose values differ */
    public function diff(self $other): array
    {
        $changed = [];
        foreach ([
            'role' => [$this->role, $other->role],
            'first_name' => [$this->firstName, $other->firstName],
            'last_name' => [$this->lastName, $other->lastName],
            'starts_at' => [$this->startsAt, $other->startsAt],
            'ends_at' => [$this->endsAt, $other->endsAt],
            'status' => [$this->status, $other->status],
            'source_updated_at' => [$this->sourceUpdatedAt, $other->sourceUpdatedAt],
        ] as $field => [$a, $b]) {
            if ($a !== $b) {
                $changed[] = $field;
            }
        }

        return $changed;
    }
}
