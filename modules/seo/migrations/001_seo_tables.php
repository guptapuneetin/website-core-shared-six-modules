<?php

declare(strict_types=1);

use Platform\Core\Database\Connection;

/**
 * SEO schema: per-page metadata, redirects, and a record of what was submitted where.
 *
 * `seo_pages` holds overrides, not every page. A row exists only where somebody has set
 * something deliberately; everything else falls back to generated values. The alternative —
 * a row per page — goes stale the moment a page is renamed and leaves nobody able to tell an
 * intentional title from a leftover one.
 */
return function (Connection $db): void {
    $auto = $db->driver() === 'mysql' ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';

    $db->run("CREATE TABLE IF NOT EXISTS seo_pages (
        id {$auto},
        path VARCHAR(255) NOT NULL,
        title VARCHAR(255) NOT NULL DEFAULT '',
        description VARCHAR(500) NOT NULL DEFAULT '',
        canonical VARCHAR(500) NOT NULL DEFAULT '',
        robots VARCHAR(64) NOT NULL DEFAULT '',
        priority VARCHAR(8) NOT NULL DEFAULT '',
        changefreq VARCHAR(16) NOT NULL DEFAULT '',
        in_sitemap INT NOT NULL DEFAULT 1,
        updated_at VARCHAR(25) NOT NULL
    )");
    $db->run('CREATE UNIQUE INDEX IF NOT EXISTS ux_seo_pages_path ON seo_pages (path)');

    /*
     * Redirects, so a renamed page keeps whatever standing the old URL had.
     *
     * `hits` and `last_hit_at` show which redirects are still earning their place; without
     * them a redirect table only grows.
     */
    $db->run("CREATE TABLE IF NOT EXISTS seo_redirects (
        id {$auto},
        from_path VARCHAR(255) NOT NULL,
        to_path VARCHAR(500) NOT NULL,
        status INT NOT NULL DEFAULT 301,
        hits INT NOT NULL DEFAULT 0,
        last_hit_at VARCHAR(25) NULL,
        created_at VARCHAR(25) NOT NULL
    )");
    $db->run('CREATE UNIQUE INDEX IF NOT EXISTS ux_seo_redirects_from ON seo_redirects (from_path)');

    $db->run("CREATE TABLE IF NOT EXISTS seo_submissions (
        id {$auto},
        target VARCHAR(64) NOT NULL,
        kind VARCHAR(32) NOT NULL DEFAULT 'sitemap',
        reference VARCHAR(255) NOT NULL DEFAULT '',
        outcome VARCHAR(32) NOT NULL DEFAULT 'submitted',
        detail VARCHAR(500) NOT NULL DEFAULT '',
        submitted_at VARCHAR(25) NOT NULL
    )");
    $db->run('CREATE INDEX IF NOT EXISTS ix_seo_submissions ON seo_submissions (target, submitted_at)');
};
