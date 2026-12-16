<?php

declare(strict_types=1);

namespace EnrolmentSync\Core;

/** Lookup for "empty database" scenarios. */
final class EmptyExistingEnrolments implements ExistingEnrolments
{
    public function findByKeys(array $keys): array
    {
        return [];
    }
}
