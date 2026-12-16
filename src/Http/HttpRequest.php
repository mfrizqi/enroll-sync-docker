<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

final readonly class HttpRequest
{
    /**
     * @param array<string, string> $query
     * @param array<string, mixed> $files as in $_FILES
     */
    public function __construct(
        public string $method,
        public string $path,
        public array $query = [],
        public array $files = [],
    ) {
    }

    public static function fromGlobals(): self
    {
        $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);

        return new self(
            strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')),
            is_string($path) ? $path : '/',
            array_map('strval', array_filter($_GET, 'is_scalar')),
            $_FILES,
        );
    }
}
