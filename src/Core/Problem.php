<?php

declare(strict_types=1);

namespace EnrolmentSync\Core;

/** One validation problem on one row. $code is finer-grained than Reason (e.g. invalid_role). */
final readonly class Problem
{
    private const RANK = [
        'missing_field' => 0,
        'invalid_email' => 1,
        'invalid_role' => 2,
        'invalid_status' => 2,
        'bad_date' => 3,
        'ends_before_start' => 4,
    ];

    public function __construct(
        public string $code,
        public ?string $field,
        public string $message,
    ) {
    }

    public function rank(): int
    {
        return self::RANK[$this->code] ?? 99;
    }

    public function reason(): Reason
    {
        return match ($this->code) {
            'invalid_email' => Reason::InvalidEmail,
            'bad_date' => Reason::BadDate,
            'ends_before_start' => Reason::EndsBeforeStart,
            default => Reason::MissingField, // missing_field, invalid_role, invalid_status
        };
    }

    /** @return array{code: string, field: ?string, message: string} */
    public function toArray(): array
    {
        return ['code' => $this->code, 'field' => $this->field, 'message' => $this->message];
    }
}
