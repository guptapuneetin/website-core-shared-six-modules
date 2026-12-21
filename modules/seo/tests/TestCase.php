<?php

declare(strict_types=1);

namespace Platform\Seo\Tests;

use PHPUnit\Framework\TestCase as BaseTestCase;
use Platform\Core\App;
use Platform\Core\Config;
use Platform\Core\Database\Connection;
use Platform\Core\Support\Clock;
use Platform\Core\Testing\TestDatabase;
use Platform\Seo\Meta;
use Platform\Seo\Redirects;
use Platform\Seo\Sitemap;

abstract class TestCase extends BaseTestCase
{
    protected Connection $db;
    protected App $app;
    protected Clock $clock;
    protected Meta $meta;
    protected Redirects $redirects;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new Clock(1_766_000_000);
        $this->app = new App(Config::fromArray([
            'app'      => ['name' => 'Test', 'env' => 'development'],
            'database' => TestDatabase::config(),
            'mail'     => ['from_address' => 'no-reply@test.local', 'suppress' => true],
        ]), $this->clock);
        $this->db = $this->app->db();
        TestDatabase::reset($this->db);
        $this->app->migrate('core', App::coreMigrations());
        $this->app->migrate('seo', dirname(__DIR__) . '/migrations');

        $this->meta = new Meta($this->db, 'https://example.com', 'Example Labs', $this->clock);
        $this->redirects = new Redirects($this->db, $this->clock);
    }

    protected function sitemap(): Sitemap
    {
        return new Sitemap($this->db, 'https://example.com', $this->clock);
    }
}
