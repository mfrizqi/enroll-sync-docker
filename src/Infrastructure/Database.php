<?php

declare(strict_types=1);

namespace EnrolmentSync\Infrastructure;

final class Database
{
    /** @throws DatabaseException */
    public static function connect(Config $config, JsonLogger $logger): \PDO
    {
        $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s', $config->dbHost, $config->dbPort, $config->dbName);
        try {
            $pdo = new \PDO($dsn, $config->dbUser, $config->dbPassword, [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_EMULATE_PREPARES => false,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            ]);
            $pdo->exec("SET TIME ZONE 'UTC'");

            return $pdo;
        } catch (\PDOException $e) {
            $logger->log('error', 'db.connect_failed', ['host' => $config->dbHost, 'db' => $config->dbName, 'error' => $e->getMessage()]);
            throw new DatabaseException('Could not connect to the database. Check the DB_* settings and that PostgreSQL is running.');
        }
    }
}
