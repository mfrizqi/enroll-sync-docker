<?php

declare(strict_types=1);

namespace EnrolmentSync\Core;

/** Parses offset-less ISO-8601 local timestamps in the institution's timezone into UTC epoch seconds. */
final class LocalTime
{
    private \DateTimeZone $zone;

    public function __construct(string $timezone = 'Pacific/Auckland')
    {
        $this->zone = new \DateTimeZone($timezone);
    }

    /** Returns null for anything that is not a real wall-clock time (bad format, Feb 30, DST gap, offsets). */
    public function toUtcEpoch(string $raw): ?int
    {
        $raw = Normalizer::clean($raw);
        if (!preg_match('/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2})(?::(\d{2}))?$/', $raw, $m)) {
            return null;
        }
        $normalised = $m[1] . ' ' . $m[2] . ':' . ($m[3] ?? '00');

        $dt = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $normalised, $this->zone);
        if ($dt === false) {
            return null;
        }
        $errors = \DateTimeImmutable::getLastErrors();
        if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
            return null;
        }
        // Round-trip catches overflow (24:00, Feb 30) and nonexistent times in a DST gap.
        if ($dt->format('Y-m-d H:i:s') !== $normalised) {
            return null;
        }

        $timestamp = $dt->getTimestamp();

        // A wall time that occurs twice (clocks went back) resolves to its FIRST occurrence, the daylight-time one.
        $earlier = (new \DateTimeImmutable('@' . ($timestamp - 3600)))->setTimezone($this->zone);
        if ($earlier->format('Y-m-d H:i:s') === $normalised) {
            return $timestamp - 3600;
        }

        return $timestamp;
    }
}
