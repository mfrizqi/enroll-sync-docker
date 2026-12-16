<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Support;

final class TempCsv
{
    public const HEADER = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at';

    /** @var list<string> */
    private static array $files = [];

    public static function write(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'enrol');
        file_put_contents($path, $content);
        self::$files[] = $path;
        register_shutdown_function(static fn () => @unlink($path));

        return $path;
    }

    /** @param list<string> $rows data rows without header */
    public static function rows(array $rows): string
    {
        return self::write(self::HEADER . "\n" . implode("\n", $rows) . "\n");
    }

    public static function row(
        string $email = 'a@example.com',
        string $course = 'CS101',
        string $role = 'student',
        string $updated = '2026-03-01T10:00:00',
        string $start = '2026-03-02T09:00:00',
        string $end = '2026-06-30T17:00:00',
        string $status = 'active',
        string $first = 'Aroha',
        string $last = 'Smith',
    ): string {
        return implode(',', [$email, $first, $last, $course, $role, $start, $end, $status, $updated]);
    }
}
