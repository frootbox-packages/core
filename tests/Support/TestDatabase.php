<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Tests\Support;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;

/**
 * The database the tests run against.
 *
 * DATABASE_URL defaults to in-memory SQLite (phpunit.xml.dist). The CI sets
 * it to MySQL and MariaDB.
 */
final class TestDatabase
{
    public static function url(): string
    {
        $url = getenv('DATABASE_URL');

        return \is_string($url) && '' !== $url ? $url : 'pdo-sqlite:///:memory:';
    }

    /**
     * Drops tables so the next test starts empty, also on MySQL and MariaDB.
     */
    public static function dropTables(Connection $connection, string ...$tables): void
    {
        $schemaManager = $connection->createSchemaManager();

        foreach ($tables as $table) {
            if ($schemaManager->tablesExist([$table])) {
                $connection->executeStatement($connection->getDatabasePlatform()->getDropTableSQL($table));
            }
        }
    }

    /**
     * Drops every table, so the next test starts empty also on MySQL and
     * MariaDB without a list of tables that forgets a new one. The
     * database of the tests holds nothing else.
     */
    public static function dropAll(Connection $connection): void
    {
        $platform = $connection->getDatabasePlatform();
        $tables = $connection->createSchemaManager()->listTableNames();
        $mysql = $platform instanceof AbstractMySQLPlatform;

        if ($mysql) {
            $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        }

        try {
            foreach ($tables as $table) {
                $connection->executeStatement($platform->getDropTableSQL($connection->quoteSingleIdentifier($table)));
            }
        } finally {
            if ($mysql) {
                $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
            }
        }
    }
}
