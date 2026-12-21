<?php

declare(strict_types=1);

namespace Platform\Inventory\Tests;

use PHPUnit\Framework\TestCase as BaseTestCase;
use Platform\Core\App;
use Platform\Core\Config;
use Platform\Core\Database\Connection;
use Platform\Core\Support\Clock;
use Platform\Core\Testing\TestDatabase;
use Platform\Inventory\Items;
use Platform\Inventory\Stock;

abstract class TestCase extends BaseTestCase
{
    protected Connection $db;
    protected App $app;
    protected Clock $clock;
    protected Items $items;
    protected Stock $stock;
    protected int $store;
    protected int $lab;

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
        $this->app->migrate('inventory', dirname(__DIR__) . '/migrations');

        $this->items = new Items($this->db, $this->clock);
        $this->stock = new Stock($this->db, $this->clock);

        $this->store = $this->db->insert('inv_locations', ['code' => 'STORE', 'name' => 'Main store', 'active' => 1]);
        $this->lab = $this->db->insert('inv_locations', ['code' => 'LAB', 'name' => 'Laboratory', 'active' => 1]);
    }

    /** @param array<string,mixed> $extra */
    protected function item(string $sku = 'AB-100', array $extra = []): int
    {
        [$id] = $this->items->create(['sku' => $sku, 'name' => 'Anti-CD3 antibody', 'unit' => 'vial'] + $extra);

        return (int)$id;
    }

    protected function receive(int $itemId, int $quantity, ?int $locationId = null, ?int $batchId = null): void
    {
        [, $errors] = $this->stock->move([
            'item_id' => $itemId, 'location_id' => $locationId ?? $this->store,
            'batch_id' => $batchId, 'quantity' => $quantity, 'kind' => 'receipt',
        ]);
        self::assertSame([], $errors, 'setup receipt should succeed');
    }
}
