<?php

declare(strict_types=1);

namespace EnrolmentSync\Infrastructure;

final readonly class Config
{
    public function __construct(
        public string $dbHost,
        public int $dbPort,
        public string $dbName,
        public string $dbUser,
        public string $dbPassword,
        public ?string $logPath,
        public string $storagePath = '',
    ) {
    }

    /**
     * @param array<string, string>|null $env defaults to the process environment
     * @throws ConfigException
     */
    public static function fromEnv(?array $env = null): self
    {
        $env ??= array_map('strval', getenv());

        $missing = array_values(array_filter(
            ['DB_HOST', 'DB_NAME', 'DB_USER'],
            static fn (string $k): bool => trim($env[$k] ?? '') === '',
        ));
        if ($missing !== []) {
            throw new ConfigException('Missing required environment variable(s): ' . implode(', ', $missing) . '.');
        }

        $port = $env['DB_PORT'] ?? '5432';
        if (!ctype_digit($port) || (int) $port < 1 || (int) $port > 65535) {
            throw new ConfigException('DB_PORT must be a number between 1 and 65535.');
        }

        $logPath = array_key_exists('LOG_PATH', $env) ? $env['LOG_PATH'] : dirname(__DIR__, 2) . '/var/log/sync.log';

        return new self(
            $env['DB_HOST'],
            (int) $port,
            $env['DB_NAME'],
            $env['DB_USER'],
            $env['DB_PASSWORD'] ?? '',
            $logPath === '' ? null : $logPath,
            rtrim($env['STORAGE_PATH'] ?? dirname(__DIR__, 2) . '/var/storage', '/'),
        );
    }
}
