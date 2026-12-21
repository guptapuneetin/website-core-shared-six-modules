<?php

declare(strict_types=1);

namespace Platform\Core\Tests;

use PHPUnit\Framework\TestCase as BaseTestCase;
use Platform\Core\App;
use Platform\Core\Config;
use Platform\Core\Database\Connection;
use Platform\Core\Support\Clock;
use Platform\Core\Testing\TestDatabase;

/**
 * A fresh in-memory database per test, migrated from the real migration files.
 *
 * In-memory so tests are fast and cannot leave state behind; migrated from the real files
 * rather than a hand-written schema so a migration that does not actually run is caught
 * here rather than on a client's server.
 */
abstract class TestCase extends BaseTestCase
{
    protected Connection $db;
    protected App $app;
    protected Clock $clock;

    protected function setUp(): void
    {
        parent::setUp();
        // A fixed clock, so anything asserting on timestamps or expiry is deterministic.
        $this->clock = new Clock(1_766_000_000);
        $this->app = new App(Config::fromArray([
            'app'      => ['name' => 'Test', 'url' => 'https://test.local', 'env' => 'development'],
            'database' => TestDatabase::config(),
            'mail'     => ['from_address' => 'no-reply@test.local', 'from_name' => 'Test', 'suppress' => true],
            'view'     => ['paths' => [__DIR__ . '/fixtures/views']],
        ]), $this->clock);
        $this->db = $this->app->db();
        TestDatabase::reset($this->db);
        $this->app->migrate('core', App::coreMigrations());
    }
}
