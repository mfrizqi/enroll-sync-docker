<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Core\LocalTime;
use PHPUnit\Framework\TestCase;

final class LocalTimeTest extends TestCase
{
    private function utc(?int $epoch): ?string
    {
        return $epoch === null ? null : gmdate('Y-m-d\TH:i:s\Z', $epoch);
    }

    public function testSummerTimeIsUtcPlus13(): void
    {
        self::assertSame('2026-03-10T20:00:00Z', $this->utc((new LocalTime())->toUtcEpoch('2026-03-11T09:00:00')));
    }

    public function testWinterTimeIsUtcPlus12(): void
    {
        self::assertSame('2026-07-01T00:00:00Z', $this->utc((new LocalTime())->toUtcEpoch('2026-07-01T12:00:00')));
    }

    public function testSpaceSeparatorAndMissingSecondsAreAccepted(): void
    {
        $t = new LocalTime();
        self::assertSame($t->toUtcEpoch('2026-07-01T12:00:00'), $t->toUtcEpoch('2026-07-01 12:00'));
    }

    public function testImpossibleOrMalformedValuesAreRejected(): void
    {
        $t = new LocalTime();
        foreach (['2026-02-30T09:00:00', '2026-13-01T09:00:00', '2026-03-11T24:00:00', 'tomorrow', '11/03/2026', '2026-03-11', '2026-03-11T09:00:00Z', '2026-03-11T09:00:00+13:00'] as $bad) {
            self::assertNull($t->toUtcEpoch($bad), $bad);
        }
    }
}
