<?php

declare(strict_types=1);

namespace EnrolmentSync\Core;

final readonly class ValidationResult
{
    /** @param list<Problem> $problems */
    public function __construct(
        public ?EnrolmentRecord $record,
        public array $problems,
    ) {
    }

    public function primaryProblem(): ?Problem
    {
        $best = null;
        foreach ($this->problems as $p) {
            if ($best === null || $p->rank() < $best->rank()) {
                $best = $p;
            }
        }

        return $best;
    }
}
