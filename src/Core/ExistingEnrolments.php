<?php

declare(strict_types=1);

namespace EnrolmentSync\Core;

interface ExistingEnrolments
{
    /**
     * @param list<string> $keys EnrolmentRecord::key() values
     * @return array<string, EnrolmentRecord> stored records keyed by key(); absent keys are not stored yet
     */
    public function findByKeys(array $keys): array;
}
