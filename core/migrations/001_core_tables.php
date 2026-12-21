<?php

declare(strict_types=1);

use Platform\Core\Database\Connection;

/**
 * The tables every module relies on: users, their tokens and sign-in attempts, settings,
 * the mail queue and the activity log.
 *
 * Portable types only — VARCHAR, TEXT, INT — so the same file runs on SQLite and MySQL.
 * Timestamps are stored as ISO-8601 UTC strings rather than a native date type, because
 * SQLite has none and a sortable string behaves identically on both.
 */
return function (Connection $db): void {
    $auto = $db->driver() === 'mysql' ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';

    $db->run("CREATE TABLE IF NOT EXISTS users (
        id {$auto},
        email VARCHAR(191) NOT NULL,
        name VARCHAR(191) NOT NULL DEFAULT '',
        password VARCHAR(255) NOT NULL,
        role VARCHAR(32) NOT NULL DEFAULT 'user',
        phone VARCHAR(32) NOT NULL DEFAULT '',
        email_confirmed_at VARCHAR(25) NULL,
        last_login_at VARCHAR(25) NULL,
        created_at VARCHAR(25) NOT NULL,
        updated_at VARCHAR(25) NOT NULL
    )");
    // Unique at the database, not only in PHP: two simultaneous sign-ups would otherwise
    // both pass the "is this address taken" check and both insert.
    $db->run('CREATE UNIQUE INDEX IF NOT EXISTS ux_users_email ON users (email)');

    $db->run("CREATE TABLE IF NOT EXISTS auth_tokens (
        id {$auto},
        user_id INT NOT NULL,
        kind VARCHAR(32) NOT NULL,
        token_hash VARCHAR(64) NOT NULL,
        expires_at VARCHAR(25) NOT NULL,
        created_at VARCHAR(25) NOT NULL
    )");
    $db->run('CREATE UNIQUE INDEX IF NOT EXISTS ux_auth_tokens_hash ON auth_tokens (token_hash)');
    $db->run('CREATE INDEX IF NOT EXISTS ix_auth_tokens_user ON auth_tokens (user_id, kind)');

    $db->run("CREATE TABLE IF NOT EXISTS auth_attempts (
        id {$auto},
        email VARCHAR(191) NOT NULL,
        ip VARCHAR(45) NOT NULL DEFAULT '',
        succeeded INT NOT NULL DEFAULT 0,
        attempted_at VARCHAR(25) NOT NULL
    )");
    // The throttle counts by (email, attempted_at) and by (ip, attempted_at) on every
    // sign-in, so both need an index or the check slows down as the table grows.
    $db->run('CREATE INDEX IF NOT EXISTS ix_auth_attempts_email ON auth_attempts (email, attempted_at)');
    $db->run('CREATE INDEX IF NOT EXISTS ix_auth_attempts_ip ON auth_attempts (ip, attempted_at)');

    $db->run("CREATE TABLE IF NOT EXISTS settings (
        id {$auto},
        key_name VARCHAR(128) NOT NULL,
        value TEXT NOT NULL
    )");
    $db->run('CREATE UNIQUE INDEX IF NOT EXISTS ux_settings_key ON settings (key_name)');

    $db->run("CREATE TABLE IF NOT EXISTS mail_queue (
        id {$auto},
        to_address VARCHAR(191) NOT NULL,
        reply_to VARCHAR(191) NOT NULL DEFAULT '',
        subject VARCHAR(255) NOT NULL DEFAULT '',
        body TEXT NOT NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'pending',
        attempts INT NOT NULL DEFAULT 0,
        sent_at VARCHAR(25) NULL,
        created_at VARCHAR(25) NOT NULL,
        updated_at VARCHAR(25) NOT NULL
    )");
    $db->run('CREATE INDEX IF NOT EXISTS ix_mail_queue_status ON mail_queue (status, id)');

    $db->run("CREATE TABLE IF NOT EXISTS activity_log (
        id {$auto},
        action VARCHAR(64) NOT NULL,
        detail VARCHAR(1000) NOT NULL DEFAULT '',
        user_id INT NULL,
        entity VARCHAR(64) NOT NULL DEFAULT '',
        entity_id INT NULL,
        ip VARCHAR(45) NOT NULL DEFAULT '',
        created_at VARCHAR(25) NOT NULL
    )");
    $db->run('CREATE INDEX IF NOT EXISTS ix_activity_entity ON activity_log (entity, entity_id)');
    $db->run('CREATE INDEX IF NOT EXISTS ix_activity_created ON activity_log (created_at)');
};
