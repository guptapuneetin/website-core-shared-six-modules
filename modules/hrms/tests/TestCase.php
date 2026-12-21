<?php

declare(strict_types=1);

namespace Platform\Hrms\Tests;

use PHPUnit\Framework\TestCase as BaseTestCase;
use Platform\Core\App;
use Platform\Core\Config;
use Platform\Core\Database\Connection;
use Platform\Core\Support\Clock;
use Platform\Core\Testing\TestDatabase;
use Platform\Hrms\Employees;
use Platform\Hrms\Leave;
use Platform\Hrms\WorkingDays;

abstract class TestCase extends BaseTestCase
{
    protected Connection $db;
    protected App $app;
    protected Clock $clock;
    protected Employees $employees;
    protected Leave $leave;
    protected WorkingDays $workingDays;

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
        $this->app->migrate('hrms', dirname(__DIR__) . '/migrations');

        $this->employees = new Employees($this->db, $this->clock);
        $this->workingDays = new WorkingDays($this->db);
        $this->leave = new Leave($this->db, $this->workingDays, $this->clock);
    }

    protected function employee(string $name = 'Priya Nair', ?int $managerId = null): int
    {
        [$id] = $this->employees->create([
            'name' => $name, 'joined_on' => '2024-04-01', 'department' => 'Laboratory',
            'manager_id' => $managerId,
        ]);

        return (int)$id;
    }

    /** An annual-leave type with 20 days, which most leave tests need. */
    protected function annualLeave(int $days = 20, int $requiresNote = 0): int
    {
        return $this->db->insert('hr_leave_types', [
            'code' => 'AL' . $requiresNote, 'name' => 'Annual leave',
            'annual_days_x100' => $days * 100, 'requires_note' => $requiresNote, 'active' => 1,
        ]);
    }
}
