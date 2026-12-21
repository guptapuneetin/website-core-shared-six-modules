<?php

declare(strict_types=1);

namespace Platform\Core\Testing;

use Platform\Core\Database\Connection;

/**
 * Database settings for a test run, and a way to start each test from an empty schema.
 *
 * This exists so the suites can run against MySQL as well as SQLite without a second set of
 * tests. The reason that matters: SQLite and MySQL differ in ways that are invisible until
 * they bite — MySQL silently ignores an inline column-level REFERENCES on InnoDB, so an
 * ON DELETE written that way passes every SQLite test and quietly keeps orphans in
 * production. A suite that only ever runs on SQLite cannot catch that class of bug, and
 * reading the schema carefully is a weaker guarantee than running it.
 *
 * Defaults to in-memory SQLite, so running the tests needs nothing installed. Set
 * DB_DRIVER=mysql (with DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME, DB_PASSWORD) to run the
 * same tests against a real MySQL database.
 */
final class TestDatabase
{
    /** @return array<string,mixed> */
    public static function config(): array
    {
        if (strtolower((string)(getenv('DB_DRIVER') ?: 'sqlite')) !== 'mysql') {
            return ['driver' => 'sqlite', 'database' => ':memory:'];
        }

        return [
            'driver'   => 'mysql',
            'host'     => (string)(getenv('DB_HOST') ?: '127.0.0.1'),
            'port'     => (int)(getenv('DB_PORT') ?: 3306),
            'database' => (string)(getenv('DB_DATABASE') ?: 'platform_test'),
            'username' => (string)(getenv('DB_USERNAME') ?: 'root'),
            'password' => (string)(getenv('DB_PASSWORD') ?: ''),
        ];
    }

    public static function isMysql(): bool
    {
        return strtolower((string)(getenv('DB_DRIVER') ?: 'sqlite')) === 'mysql';
    }

    /**
     * Drop every table, so a test starts from nothing.
     *
     * An in-memory SQLite database is already empty, so this only does work on MySQL, where
     * the database persists between tests. Foreign key checks are suspended for the drop
     * because the tables reference each other and there is no ordering that satisfies all of
     * them — they are restored immediately afterwards, since the point of the exercise is to
     * prove the constraints work.
     */
    public static function reset(Connection $db): void
    {
        if ($db->driver() !== 'mysql') {
            return;
        }

        $db->run('SET FOREIGN_KEY_CHECKS = 0');
        try {
            foreach ($db->all('SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE()') as $row) {
                $db->run('DROP TABLE IF EXISTS ' . $db->quote((string)$row['t']));
            }
        } finally {
            $db->run('SET FOREIGN_KEY_CHECKS = 1');
        }
    }
}
