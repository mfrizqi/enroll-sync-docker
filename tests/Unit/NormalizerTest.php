<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Core\Normalizer;
use PHPUnit\Framework\TestCase;

final class NormalizerTest extends TestCase
{
    public function testEmailIsTrimmedAndLowercased(): void
    {
        self::assertSame('user@example.com', Normalizer::email("  USER@Example.COM \t"));
        self::assertSame('user@example.com', Normalizer::email("\u{00A0}User@example.com\u{200B}"));
    }

    public function testNamesAreTitleCasedWhenAllUpperOrAllLower(): void
    {
        self::assertSame('Aroha Te Rangi', Normalizer::name('  aroha   TE   rangi '));
        self::assertSame("O'Brien", Normalizer::name("O'BRIEN"));
        self::assertSame("O'Brien", Normalizer::name("o\u{2019}brien"));
        self::assertSame('Mary-Jane', Normalizer::name('mary-jane'));
    }

    public function testMixedCaseNamesAreLeftAlone(): void
    {
        self::assertSame('McDonald', Normalizer::name('McDonald'));
        self::assertSame('DeLuca', Normalizer::name('DeLuca'));
    }

    public function testControlCharactersAreRemovedFromNames(): void
    {
        self::assertSame('Ana Lee', Normalizer::name("ana\t\x07 lee"));
    }

    public function testRoleAndStatusTokensAreLowercased(): void
    {
        self::assertSame('teacher', Normalizer::token(' Teacher '));
    }

    public function testCourseCodeIsUppercased(): void
    {
        self::assertSame('CS101', Normalizer::courseCode(' cs101 '));
    }
}
