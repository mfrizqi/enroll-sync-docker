<?php

declare(strict_types=1);

namespace EnrolmentSync\Infrastructure;

final class SchemaInstaller
{
    private const LOCK_KEY = 7420013;

    public function __construct(
        private readonly \PDO $pdo,
        private readonly JsonLogger $logger,
        private readonly string $schemaFile = __DIR__ . '/../../db/schema.sql',
    ) {
    }

    /** @throws DatabaseException */
    public function install(): void
    {
        $sql = @file_get_contents($this->schemaFile);
        if ($sql === false) {
            throw new DatabaseException('Schema file db/schema.sql could not be read.');
        }
        try {
            $this->pdo->beginTransaction();
            // Serialise concurrent installs: CREATE TABLE IF NOT EXISTS can still race.
            $this->pdo->prepare('SELECT pg_advisory_xact_lock(?)')->execute([self::LOCK_KEY]);
            $this->pdo->exec($sql);
            $this->pdo->commit();
        } catch (\PDOException $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            $this->logger->log('error', 'db.schema_failed', ['error' => $e->getMessage()]);
            throw new DatabaseException('Creating the schema failed. See the log for details.');
        }
    }
}
