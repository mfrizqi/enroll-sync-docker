<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Support;

use EnrolmentSync\Infrastructure\Config;
use EnrolmentSync\Infrastructure\Database;
use EnrolmentSync\Infrastructure\JsonLogger;

/** Creates a throw-away database per test class so tests never touch the developer's data. */
final class TestDatabase
{
    public readonly string $name;
    public readonly Config $config;

    private function __construct(Config $base, string $name)
    {
        $this->name = $name;
        $this->config = new Config($base->dbHost, $base->dbPort, $name, $base->dbUser, $base->dbPassword, null);
    }

    /** Returns null when no database is configured (tests then skip). */
    public static function create(): ?self
    {
        if ((getenv('DB_HOST') ?: '') === '') {
            return null;
        }
        $base = Config::fromEnv(array_map('strval', getenv()));
        $admin = Database::connect($base, new JsonLogger(null));
        $name = 'sync_test_' . bin2hex(random_bytes(4));
        $admin->exec('CREATE DATABASE ' . $name);

        return new self($base, $name);
    }

    public function pdo(): \PDO
    {
        return Database::connect($this->config, new JsonLogger(null));
    }

    public function drop(): void
    {
        $base = new Config($this->config->dbHost, $this->config->dbPort, getenv('DB_NAME') ?: 'postgres', $this->config->dbUser, $this->config->dbPassword, null);
        Database::connect($base, new JsonLogger(null))->exec('DROP DATABASE IF EXISTS ' . $this->name . ' WITH (FORCE)');
    }
}
