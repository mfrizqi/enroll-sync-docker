<?php

declare(strict_types=1);

namespace EnrolmentSync\Core;

final class RowValidator
{
    public const ROLES = ['student', 'teacher', 'assistant'];
    public const STATUSES = ['active', 'suspended'];

    public function __construct(private readonly LocalTime $time = new LocalTime())
    {
    }

    public function validate(RawRow $row): ValidationResult
    {
        $problems = [];
        $v = [];
        $normalisers = [
            'email' => Normalizer::email(...),
            'first_name' => Normalizer::name(...),
            'last_name' => Normalizer::name(...),
            'course_code' => Normalizer::courseCode(...),
            'role' => Normalizer::token(...),
            'status' => Normalizer::token(...),
            'starts_at' => Normalizer::clean(...),
            'ends_at' => Normalizer::clean(...),
            'source_updated_at' => Normalizer::clean(...),
        ];

        foreach ($normalisers as $col => $normalise) {
            $value = $normalise($row->fields[$col] ?? '');
            if ($value === '') {
                $problems[] = new Problem('missing_field', $col, "Required field <code>{$col}</code> is empty or missing");
                continue;
            }
            $v[$col] = $value;
        }

        if (isset($v['email']) && !self::isValidEmail($v['email'])) {
            $problems[] = new Problem('invalid_email', 'email', "<code>{$v['email']}</code> is not a valid email address");
            unset($v['email']);
        }
        if (isset($v['role']) && !in_array($v['role'], self::ROLES, true)) {
            $problems[] = new Problem('invalid_role', 'role', "Role <code>{$v['role']}</code> must be one of: <code>" . implode(', ', self::ROLES),"</code>");
        }
        if (isset($v['status']) && !in_array($v['status'], self::STATUSES, true)) {
            $problems[] = new Problem('invalid_status', 'status', "Status <code>{$v['status']}</code> must be one of: <code>" . implode(', ', self::STATUSES), "</code>");
        }

        $epoch = [];
        foreach (['starts_at', 'ends_at', 'source_updated_at'] as $col) {
            if (!isset($v[$col])) {
                continue;
            }
            $t = $this->time->toUtcEpoch($v[$col]);
            if ($t === null) {
                $problems[] = new Problem('bad_date', $col, "<code>{$v[$col]}</code> is not a valid local date-time (expected <code>YYYY-MM-DDTHH:MM[:SS]</code>)");
                continue;
            }
            $epoch[$col] = $t;
        }
        if (isset($epoch['starts_at'], $epoch['ends_at']) && $epoch['ends_at'] < $epoch['starts_at']) {
            $problems[] = new Problem('ends_before_start', 'ends_at', '<code>ends_at is earlier than starts_at</code>');
        }

        if ($problems !== []) {
            return new ValidationResult(null, $problems);
        }

        return new ValidationResult(new EnrolmentRecord(
            $v['email'],
            $v['course_code'],
            $v['role'],
            $v['first_name'],
            $v['last_name'],
            $epoch['starts_at'],
            $epoch['ends_at'],
            $v['status'],
            $epoch['source_updated_at'],
        ), []);
    }

    private static function isValidEmail(string $email): bool
    {
        if (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }

        return str_contains(substr($email, (int) strrpos($email, '@') + 1), '.');
    }
}
