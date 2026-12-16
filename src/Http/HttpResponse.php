<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

final class HttpResponse
{
    /** @param array<string, string> $headers @param string|\Closure(): void $body */
    public function __construct(
        public readonly int $status,
        public readonly array $headers = [],
        public readonly string|\Closure $body = '',
    ) {
    }

    public static function json(int $status, mixed $data): self
    {
        return new self(
            $status,
            ['Content-Type' => 'application/json; charset=utf-8'],
            json_encode($data, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '{}',
        );
    }

    public static function error(int $status, string $code, string $message): self
    {
        return self::json($status, ['error' => ['code' => $code, 'message' => $message]]);
    }

    public static function download(string $path, string $contentType, string $filename): self
    {
        return new self(
            200,
            [
                'Content-Type' => $contentType,
                'Content-Disposition' => 'attachment; filename="' . $filename . '"',
                'Content-Length' => (string) filesize($path),
            ],
            static function () use ($path): void {
                readfile($path);
            },
        );
    }

    public function bodyAsString(): string
    {
        if (is_string($this->body)) {
            return $this->body;
        }
        ob_start();
        ($this->body)();

        return (string) ob_get_clean();
    }

    public function emit(): void
    {
        http_response_code($this->status);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value);
        }
        if (is_string($this->body)) {
            echo $this->body;

            return;
        }
        ($this->body)();
    }
}
