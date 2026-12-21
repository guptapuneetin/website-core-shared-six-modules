<?php

declare(strict_types=1);

use Platform\Core\Database\Connection;

/**
 * Careers schema: the organisation's own vacancies, applications against them, and an
 * aggregated feed of openings advertised elsewhere.
 *
 * Own vacancies and aggregated openings are separate tables on purpose. They differ in
 * every way that matters: one can be applied to here and is edited by an administrator; the
 * other is a third party's advertisement that must link out, carries no application, and is
 * replaced wholesale when the feed refreshes. One table with a flag would mean every query
 * carrying that distinction, and the first query that forgot it would invite somebody to
 * apply to a job that is not ours to fill.
 *
 * Foreign keys are declared as table-level FOREIGN KEY clauses, not inline on the column.
 * MySQL parses but silently ignores an inline REFERENCES on InnoDB, so an ON DELETE written
 * that way works on SQLite and quietly does nothing on MySQL — the worst kind of difference,
 * because the tests pass and the production database keeps orphans nobody looks for.
 */
return function (Connection $db): void {
    $auto = $db->driver() === 'mysql' ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';

    $db->run("CREATE TABLE IF NOT EXISTS cr_vacancies (
        id {$auto},
        reference VARCHAR(32) NOT NULL,
        slug VARCHAR(255) NOT NULL,
        title VARCHAR(191) NOT NULL,
        department VARCHAR(128) NOT NULL DEFAULT '',
        location VARCHAR(128) NOT NULL DEFAULT '',
        employment_type VARCHAR(32) NOT NULL DEFAULT 'permanent',
        summary VARCHAR(500) NOT NULL DEFAULT '',
        description TEXT NOT NULL DEFAULT '',
        requirements TEXT NOT NULL DEFAULT '',
        experience_years INT NOT NULL DEFAULT 0,
        status VARCHAR(16) NOT NULL DEFAULT 'draft',
        closes_on VARCHAR(10) NULL,
        published_at VARCHAR(25) NULL,
        closed_at VARCHAR(25) NULL,
        created_at VARCHAR(25) NOT NULL,
        updated_at VARCHAR(25) NOT NULL
    )");
    $db->run('CREATE UNIQUE INDEX IF NOT EXISTS ux_cr_vacancies_ref ON cr_vacancies (reference)');
    $db->run('CREATE UNIQUE INDEX IF NOT EXISTS ux_cr_vacancies_slug ON cr_vacancies (slug)');
    $db->run('CREATE INDEX IF NOT EXISTS ix_cr_vacancies_open ON cr_vacancies (status, closes_on)');

    $db->run("CREATE TABLE IF NOT EXISTS cr_applications (
        id {$auto},
        vacancy_id INT NOT NULL,
        user_id INT NULL,
        resume_id INT NULL,
        name VARCHAR(191) NOT NULL,
        email VARCHAR(191) NOT NULL,
        phone VARCHAR(48) NOT NULL DEFAULT '',
        note TEXT NOT NULL DEFAULT '',
        stage VARCHAR(32) NOT NULL DEFAULT 'received',
        stage_note VARCHAR(500) NOT NULL DEFAULT '',
        withdrawn_at VARCHAR(25) NULL,
        created_at VARCHAR(25) NOT NULL,
        updated_at VARCHAR(25) NOT NULL,
        FOREIGN KEY (vacancy_id) REFERENCES cr_vacancies(id) ON DELETE CASCADE
    )");
    // One application per person per vacancy: a double submission is a mistake, not two
    // candidates, and two rows means two reviewers reading the same person independently.
    $db->run('CREATE UNIQUE INDEX IF NOT EXISTS ux_cr_applications ON cr_applications (vacancy_id, email)');
    $db->run('CREATE INDEX IF NOT EXISTS ix_cr_applications_stage ON cr_applications (vacancy_id, stage)');

    /*
     * Openings advertised elsewhere.
     *
     * `source_key` identifies the feed a row came from, so one feed can be replaced without
     * touching another's rows. `apply_url` is required: without somewhere to send people,
     * an aggregated listing is a dead end that wastes the reader's time.
     */
    $db->run("CREATE TABLE IF NOT EXISTS cr_openings (
        id {$auto},
        source_key VARCHAR(64) NOT NULL,
        external_id VARCHAR(191) NOT NULL DEFAULT '',
        slug VARCHAR(255) NOT NULL,
        title VARCHAR(191) NOT NULL,
        employer VARCHAR(191) NOT NULL DEFAULT '',
        location VARCHAR(191) NOT NULL DEFAULT '',
        summary VARCHAR(1000) NOT NULL DEFAULT '',
        apply_url VARCHAR(500) NOT NULL,
        closes_on VARCHAR(10) NULL,
        fetched_at VARCHAR(25) NOT NULL
    )");
    $db->run('CREATE UNIQUE INDEX IF NOT EXISTS ux_cr_openings_slug ON cr_openings (slug)');
    $db->run('CREATE INDEX IF NOT EXISTS ix_cr_openings_source ON cr_openings (source_key, closes_on)');
};
