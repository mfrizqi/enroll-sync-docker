<?php

declare(strict_types=1);

namespace EnrolmentSync\Core;

final class Normalizer
{
    private const SPACE = '[\s\x{00A0}\x{200B}\x{FEFF}]';

    /** Valid UTF-8, trimmed. Non-UTF-8 input is read as Windows-1252. */
    public static function clean(string $raw): string
    {
        if (!mb_check_encoding($raw, 'UTF-8')) {
            $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
        }

        return preg_replace('/^' . self::SPACE . '+|' . self::SPACE . '+$/u', '', $raw) ?? '';
    }

    public static function email(string $raw): string
    {
        return mb_strtolower(self::clean($raw));
    }

    public static function courseCode(string $raw): string
    {
        return mb_strtoupper(self::clean($raw));
    }

    /** role / status: trimmed, lower-case. */
    public static function token(string $raw): string
    {
        return mb_strtolower(self::clean($raw));
    }

    /**
     * Collapse whitespace, drop control characters, straighten apostrophes, and title-case each word part
     * that is ALL upper or ALL lower. Mixed-case parts (McDonald, DeLuca) are left as typed.
     */
    public static function name(string $raw): string
    {
        $s = self::clean($raw);
        $s = preg_replace('/' . self::SPACE . '+/u', ' ', $s) ?? '';
        $s = preg_replace('/[\p{Cc}\p{Cf}]/u', '', $s) ?? '';
        $s = preg_replace('/' . self::SPACE . '+/u', ' ', $s) ?? '';
        $s = trim(str_replace("\u{2019}", "'", $s));

        return preg_replace_callback(
            "/[^\\s\\-'.]+/u",
            static fn (array $m): string => self::caseWord($m[0]),
            $s,
        ) ?? $s;
    }

    private static function caseWord(string $word): string
    {
        $lower = mb_strtolower($word);
        if ($word !== $lower && $word !== mb_strtoupper($word)) {
            return $word;
        }

        return mb_strtoupper(mb_substr($lower, 0, 1)) . mb_substr($lower, 1);
    }
}
