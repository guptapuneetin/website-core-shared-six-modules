<?php

declare(strict_types=1);

namespace Platform\Core\Tests;

use Platform\Core\Config;

final class SettingsTest extends TestCase
{
    public function testSetThenGet(): void
    {
        $settings = $this->app->settings();
        $settings->set('company_name', 'Acme Instruments');
        self::assertSame('Acme Instruments', $settings->get('company_name'));
        self::assertTrue($settings->has('company_name'));
    }

    public function testSettingTheSameKeyTwiceUpdatesRatherThanDuplicates(): void
    {
        $settings = $this->app->settings();
        $settings->set('invoice_prefix', 'INV');
        $settings->set('invoice_prefix', 'QTN');

        self::assertSame('QTN', $settings->get('invoice_prefix'));
        self::assertSame(1, (int)$this->db->value('SELECT COUNT(*) FROM settings WHERE key_name = ?', ['invoice_prefix']));
    }

    public function testDefaultIsReturnedForAnUnsetKey(): void
    {
        self::assertSame('fallback', $this->app->settings()->get('never_set', 'fallback'));
        self::assertFalse($this->app->settings()->has('never_set'));
    }

    public function testSetManyIsAllOrNothing(): void
    {
        $settings = $this->app->settings();
        $settings->setMany(['a' => '1', 'b' => '2', 'c' => '3']);
        self::assertSame(['a' => '1', 'b' => '2', 'c' => '3'], $settings->all());
    }

    public function testConfigReadsDottedKeys(): void
    {
        $config = Config::fromArray(['database' => ['driver' => 'sqlite', 'nested' => ['deep' => 'yes']]]);
        self::assertSame('sqlite', $config->get('database.driver'));
        self::assertSame('yes', $config->get('database.nested.deep'));
        self::assertSame('default', $config->get('database.absent', 'default'));
        self::assertSame('default', $config->get('absent.path.entirely', 'default'));
    }

    public function testEnvironmentOverridesTheConfigFile(): void
    {
        putenv('APP_NAME=From Environment');
        try {
            $config = Config::fromArray(['app' => ['name' => 'From File']]);
            // A managed host or container supplies values this way.
            self::assertSame('From Environment', $config->get('app.name'));
        } finally {
            putenv('APP_NAME');
        }
    }
}
