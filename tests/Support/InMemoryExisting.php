<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Support;

use EnrolmentSync\Core\EnrolmentRecord;
use EnrolmentSync\Core\ExistingEnrolments;

final class InMemoryExisting implements ExistingEnrolments
{
    /** @var array<string, EnrolmentRecord> */
    private array $store = [];
    public int $lookups = 0;

    public function add(EnrolmentRecord $r): self
    {
        $this->store[$r->key()] = $r;

        return $this;
    }

    public function findByKeys(array $keys): array
    {
        $this->lookups++;

        return array_intersect_key($this->store, array_flip($keys));
    }
}
