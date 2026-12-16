<?php

declare(strict_types=1);

namespace EnrolmentSync\Core;

/** Running totals for an import; constant memory regardless of file size. */
final class ImportSummary
{
    public int $total = 0;
    /** @var array<string, int> */
    public array $actions = [];
    /** @var array<string, int> keyed "action:reason" */
    public array $reasons = [];
    /** Rows the database guard refused to overwrite because a newer value was stored meanwhile. */
    public int $guardSkipped = 0;

    public function add(ClassifiedRow $row): void
    {
        $this->total++;
        $a = $row->action->value;
        $this->actions[$a] = ($this->actions[$a] ?? 0) + 1;
        $k = $a . ':' . $row->reason->value;
        $this->reasons[$k] = ($this->reasons[$k] ?? 0) + 1;
    }

    public function count(Action $action): int
    {
        return $this->actions[$action->value] ?? 0;
    }

    /** @return array<string, int> */
    public function toArray(): array
    {
        $out = ['total' => $this->total];
        foreach (Action::cases() as $action) {
            $out[$action->value] = $this->count($action);
        }

        return $out;
    }
}
