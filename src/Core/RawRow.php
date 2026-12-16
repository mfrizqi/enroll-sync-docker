<?php

declare(strict_types=1);

namespace EnrolmentSync\Core;

final readonly class RawRow
{
    /** @param array<string, ?string> $fields keyed by normalised column name */
    public function __construct(
        public int $line,
        public array $fields,
    ) {
    }
}
