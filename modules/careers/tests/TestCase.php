<?php

declare(strict_types=1);

namespace Platform\Careers\Tests;

use PHPUnit\Framework\TestCase as BaseTestCase;
use Platform\Careers\Applications;
use Platform\Careers\OpeningsFeed;
use Platform\Careers\Vacancies;
use Platform\Core\App;
use Platform\Core\Config;
use Platform\Core\Database\Connection;
use Platform\Core\Support\Clock;
use Platform\Core\Testing\TestDatabase;

abstract class TestCase extends BaseTestCase
{
    protected Connection $db;
    protected App $app;
    protected Clock $clock;
    protected Vacancies $vacancies;
    protected Applications $applications;
    protected OpeningsFeed $feed;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new Clock(1_766_000_000);  // 2025-12-17
        $this->app = new App(Config::fromArray([
            'app'      => ['name' => 'Test', 'env' => 'development'],
            'database' => TestDatabase::config(),
            'mail'     => ['from_address' => 'no-reply@test.local', 'suppress' => true],
        ]), $this->clock);
        $this->db = $this->app->db();
        TestDatabase::reset($this->db);
        $this->app->migrate('core', App::coreMigrations());
        $this->app->migrate('careers', dirname(__DIR__) . '/migrations');

        $this->vacancies = new Vacancies($this->db, $this->clock);
        $this->applications = new Applications($this->db, $this->vacancies, $this->clock);
        $this->feed = new OpeningsFeed($this->db, $this->clock);
    }

    /** @param array<string,mixed> $extra */
    protected function publishedVacancy(string $title = 'Research Associate', array $extra = []): int
    {
        [$id] = $this->vacancies->create([
            'title' => $title, 'department' => 'Laboratory', 'location' => 'Pune',
            'description' => 'Develop and validate immunoassays for diagnostic products.',
        ] + $extra);
        self::assertSame([], $this->vacancies->publish((int)$id));

        return (int)$id;
    }

    /** A date a given number of days from the fixed clock. */
    protected function dateIn(int $days): string
    {
        return gmdate('Y-m-d', $this->clock->timestamp() + $days * 86400);
    }
}
