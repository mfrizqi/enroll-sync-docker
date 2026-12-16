<?php

declare(strict_types=1);

namespace EnrolmentSync\Core;

final readonly class ClassifiedRow
{
    /**
     * @param list<Problem> $problems
     * @param list<string> $changes field names that differ from the stored row (update only)
     */
    public function __construct(
        public int $line,
        public Action $action,
        public Reason $reason,
        public ?EnrolmentRecord $record = null,
        public array $problems = [],
        public ?string $detail = null,
        public array $changes = [],
    ) {
    }

    public function with(Action $action, Reason $reason, ?string $detail = null, array $changes = []): self
    {
        return new self($this->line, $action, $reason, $this->record, $this->problems, $detail, $changes);
    }

    /** @return array{line: int, action: string, reason: string} exactly the CLI contract */
    public function toCli(): array
    {
        return ['line' => $this->line, 'action' => $this->action->value, 'reason' => $this->reason->value];
    }
}
