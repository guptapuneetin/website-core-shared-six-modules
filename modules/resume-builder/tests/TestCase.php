<?php

declare(strict_types=1);

namespace Platform\ResumeBuilder\Tests;

use PHPUnit\Framework\TestCase as BaseTestCase;
use Platform\Core\App;
use Platform\Core\Config;
use Platform\Core\Database\Connection;
use Platform\Core\Support\Clock;
use Platform\Core\Testing\TestDatabase;
use Platform\ResumeBuilder\Resume;
use Platform\ResumeBuilder\Scorer;
use Platform\ResumeBuilder\Store;

abstract class TestCase extends BaseTestCase
{
    protected Connection $db;
    protected App $app;
    protected Clock $clock;
    protected Store $store;
    protected Scorer $scorer;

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
        $this->app->migrate('resume-builder', dirname(__DIR__) . '/migrations');

        $this->scorer = new Scorer();
        $this->store = new Store($this->db, $this->scorer, $this->clock);
    }

    protected function user(string $email = 'candidate@example.com'): int
    {
        return (int)$this->app->auth()->register($email, 'correct horse battery', 'A Candidate');
    }

    /** A resume that scores full marks, so a test can remove exactly one thing. */
    protected function completeResume(): Resume
    {
        return Resume::fromArray([
            'contact' => [
                'name' => 'Priya Nair', 'email' => 'priya@example.com',
                'phone' => '+91 98100 00000', 'location' => 'Pune',
            ],
            'summary' => 'Research associate with four years in immunoassay development, '
                . 'looking for a role in diagnostic product development where I can take a '
                . 'method from bench to validated kit.',
            'experience' => [[
                'title' => 'Research Associate', 'employer' => 'Serum Analytics',
                'started_on' => '2022-04', 'ended_on' => '2026-01',
                'bullets' => [
                    'Developed 3 sandwich ELISA assays from antibody pair screening to validation.',
                    'Reduced assay turnaround from 6 hours to 4 by reworking the wash protocol.',
                    'Trained 4 junior analysts on plate handling and data review.',
                ],
            ]],
            'education' => [[
                'qualification' => 'M.Sc. Biotechnology', 'institution' => 'Savitribai Phule Pune University',
                'field' => 'Biotechnology', 'started_on' => '2019', 'ended_on' => '2021',
            ]],
            'skills' => ['ELISA', 'Western blot', 'Cell culture', 'HPLC', 'Flow cytometry', 'GraphPad Prism'],
        ]);
    }
}
