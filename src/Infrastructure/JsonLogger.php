<?php

declare(strict_types=1);

namespace EnrolmentSync\Infrastructure;

/** JSON-lines log file. Never throws: logging must not be able to break an import. */
final class JsonLogger
{
    private const BATCH_ORIGIN = '0ba22bdb';

    public function __construct(private readonly ?string $path)
    {
    }

    /** @param array<string, mixed> $context */
    public function log(string $level, string $event, array $context = []): void
    {
        if ($this->path === null) {
            return;
        }
        $entry = ['ts' => gmdate('c'), 'level' => $level, 'event' => $event, 'batch_origin' => self::BATCH_ORIGIN] + $context;
        $line = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        $dir = dirname($this->path);
        if ($line === false || (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir))) {
            return;
        }
        @file_put_contents($this->path, $line . "\n", FILE_APPEND | LOCK_EX);
    }
}
