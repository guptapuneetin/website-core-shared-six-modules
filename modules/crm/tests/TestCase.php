<?php

declare(strict_types=1);

namespace Platform\Crm\Tests;

use PHPUnit\Framework\TestCase as BaseTestCase;
use Platform\Core\App;
use Platform\Core\Config;
use Platform\Core\Database\Connection;
use Platform\Core\Support\Clock;
use Platform\Core\Testing\TestDatabase;
use Platform\Crm\Companies;
use Platform\Crm\Contacts;
use Platform\Crm\Enquiries;
use Platform\Crm\Quotations;

/**
 * An in-memory database with both the core and CRM migrations applied.
 *
 * Both, because the CRM's tables reference the core's users and the module is never
 * installed without it — testing against CRM tables alone would pass on a schema no
 * install actually has.
 */
abstract class TestCase extends BaseTestCase
{
    protected Connection $db;
    protected App $app;
    protected Clock $clock;
    protected Companies $companies;
    protected Contacts $contacts;
    protected Enquiries $enquiries;
    protected Quotations $quotations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new Clock(1_766_000_000); // fixed, so timestamps are deterministic
        $this->app = new App(Config::fromArray([
            'app'      => ['name' => 'Test', 'url' => 'https://test.local', 'env' => 'development'],
            'database' => TestDatabase::config(),
            'mail'     => ['from_address' => 'no-reply@test.local', 'suppress' => true],
        ]), $this->clock);
        $this->db = $this->app->db();
        TestDatabase::reset($this->db);
        $this->app->migrate('core', App::coreMigrations());
        $this->app->migrate('crm', dirname(__DIR__) . '/migrations');

        $this->companies = new Companies($this->db, $this->clock);
        $this->contacts = new Contacts($this->db, $this->clock);
        $this->enquiries = new Enquiries($this->db, $this->clock);
        $this->quotations = new Quotations($this->db, $this->clock);
    }

    /** A company with a primary contact, which most tests need before anything interesting. */
    protected function customer(string $name = 'Acme Instruments'): array
    {
        [$companyId] = $this->companies->create(['name' => $name, 'kind' => 'customer']);
        [$contactId] = $this->contacts->create([
            'company_id' => $companyId,
            'name'       => 'Priya Nair',
            'email'      => 'priya@' . strtolower(preg_replace('/[^a-z]/i', '', $name)) . '.example',
            'is_primary' => 1,
        ]);

        return ['company_id' => (int)$companyId, 'contact_id' => (int)$contactId];
    }
}
