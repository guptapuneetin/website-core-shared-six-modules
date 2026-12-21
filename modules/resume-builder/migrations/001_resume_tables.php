<?php

declare(strict_types=1);

use Platform\Core\Database\Connection;

/**
 * Resume builder schema: saved resumes, the scoring rules and suggested training.
 *
 * A resume belongs to a user account, which is the point: a resume saved only in the
 * browser is lost when the browser is cleared, and a candidate who comes back to update
 * their CV and finds it gone does not come back again.
 *
 * `data` is the resume as JSON rather than a dozen normalised tables. A resume's shape is
 * genuinely variable — different people have publications, patents, certifications or
 * none — and normalising it buys nothing here because nothing queries inside it: it is
 * written whole, read whole and rendered whole.
 */
return function (Connection $db): void {
    $auto = $db->driver() === 'mysql' ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';

    $db->run("CREATE TABLE IF NOT EXISTS rb_resumes (
        id {$auto},
        user_id INT NOT NULL,
        title VARCHAR(191) NOT NULL DEFAULT '',
        data TEXT NOT NULL,
        bytes INT NOT NULL DEFAULT 0,
        score INT NOT NULL DEFAULT 0,
        created_at VARCHAR(25) NOT NULL,
        updated_at VARCHAR(25) NOT NULL
    )");
    // Every query is "this user's resumes", so the index matches it.
    $db->run('CREATE INDEX IF NOT EXISTS ix_rb_resumes_user ON rb_resumes (user_id, updated_at)');

    /*
     * Suggested courses and certifications, keyed by the skill gap they answer.
     *
     * A table rather than a hard-coded list, so the suggestions can be kept current without
     * a deploy — and so an install can replace them entirely for its own field.
     */
    $db->run("CREATE TABLE IF NOT EXISTS rb_suggested_training (
        id {$auto},
        skill_key VARCHAR(64) NOT NULL,
        title VARCHAR(191) NOT NULL,
        provider VARCHAR(128) NOT NULL DEFAULT '',
        url VARCHAR(255) NOT NULL DEFAULT '',
        level VARCHAR(32) NOT NULL DEFAULT 'any',
        active INT NOT NULL DEFAULT 1
    )");
    $db->run('CREATE INDEX IF NOT EXISTS ix_rb_training_skill ON rb_suggested_training (skill_key, active)');
};
