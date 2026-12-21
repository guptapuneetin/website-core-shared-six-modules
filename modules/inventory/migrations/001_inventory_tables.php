<?php

declare(strict_types=1);

use Platform\Core\Database\Connection;

/**
 * Inventory schema: items, locations, stock movements, batches and what the public sees.
 *
 * The decision the whole module rests on: **stock on hand is not a stored number.** It is the
 * sum of an append-only ledger of movements. A stored quantity that is also written by
 * receipts, issues, returns and corrections is a number that eventually disagrees with the
 * shelf, and when it does there is no way to find out where it went wrong. A ledger can be
 * read back movement by movement.
 *
 * `inv_stock_cache` exists only as a performance cache, rebuilt from the ledger. It is never
 * the authority.
 *
 * The internal/external split is one field, `visibility`, rather than two sets of tables:
 * the same physical item is both a stores record and a catalogue entry, and duplicating it
 * is how the two drift apart.
 *
 * Foreign keys are declared as table-level FOREIGN KEY clauses, not inline on the column.
 * MySQL parses but silently ignores an inline REFERENCES on InnoDB, so an ON DELETE written
 * that way works on SQLite and quietly does nothing on MySQL — the worst kind of difference,
 * because the tests pass and the production database keeps orphans nobody looks for.
 */
return function (Connection $db): void {
    $auto = $db->driver() === 'mysql' ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';

    $db->run("CREATE TABLE IF NOT EXISTS inv_items (
        id {$auto},
        sku VARCHAR(64) NOT NULL,
        name VARCHAR(255) NOT NULL,
        slug VARCHAR(255) NOT NULL,
        category VARCHAR(128) NOT NULL DEFAULT '',
        description TEXT NOT NULL DEFAULT '',
        unit VARCHAR(32) NOT NULL DEFAULT 'each',
        pack_size VARCHAR(64) NOT NULL DEFAULT '',
        hazard_class VARCHAR(64) NOT NULL DEFAULT '',
        storage VARCHAR(128) NOT NULL DEFAULT '',
        reorder_level INT NOT NULL DEFAULT 0,
        reorder_quantity INT NOT NULL DEFAULT 0,
        tracks_batches INT NOT NULL DEFAULT 0,
        -- 'internal' = stores only; 'public' = also shown in the external catalogue.
        visibility VARCHAR(16) NOT NULL DEFAULT 'internal',
        list_price_minor INT NOT NULL DEFAULT 0,
        currency VARCHAR(3) NOT NULL DEFAULT 'INR',
        price_on_request INT NOT NULL DEFAULT 0,
        active INT NOT NULL DEFAULT 1,
        created_at VARCHAR(25) NOT NULL,
        updated_at VARCHAR(25) NOT NULL
    )");
    $db->run('CREATE UNIQUE INDEX IF NOT EXISTS ux_inv_items_sku ON inv_items (sku)');
    $db->run('CREATE UNIQUE INDEX IF NOT EXISTS ux_inv_items_slug ON inv_items (slug)');
    $db->run('CREATE INDEX IF NOT EXISTS ix_inv_items_public ON inv_items (visibility, active, name)');

    $db->run("CREATE TABLE IF NOT EXISTS inv_locations (
        id {$auto},
        code VARCHAR(32) NOT NULL,
        name VARCHAR(128) NOT NULL,
        kind VARCHAR(32) NOT NULL DEFAULT 'store',
        active INT NOT NULL DEFAULT 1
    )");
    $db->run('CREATE UNIQUE INDEX IF NOT EXISTS ux_inv_locations_code ON inv_locations (code)');

    $db->run("CREATE TABLE IF NOT EXISTS inv_batches (
        id {$auto},
        item_id INT NOT NULL,
        batch_no VARCHAR(64) NOT NULL,
        expires_on VARCHAR(10) NULL,
        received_on VARCHAR(10) NOT NULL,
        note VARCHAR(255) NOT NULL DEFAULT '',
        FOREIGN KEY (item_id) REFERENCES inv_items(id) ON DELETE CASCADE
    )");
    $db->run('CREATE UNIQUE INDEX IF NOT EXISTS ux_inv_batches ON inv_batches (item_id, batch_no)');
    $db->run('CREATE INDEX IF NOT EXISTS ix_inv_batches_expiry ON inv_batches (expires_on)');

    /*
     * The ledger. Append-only: a mistake is corrected by a compensating movement, not by
     * editing or deleting a row, so the history of what was believed and when survives.
     *
     * `quantity` is signed — positive in, negative out — which keeps the balance a single
     * SUM rather than a pair of subqueries that can disagree.
     */
    $db->run("CREATE TABLE IF NOT EXISTS inv_movements (
        id {$auto},
        item_id INT NOT NULL,
        location_id INT NOT NULL,
        batch_id INT NULL,
        quantity INT NOT NULL,
        kind VARCHAR(32) NOT NULL,
        reference VARCHAR(64) NOT NULL DEFAULT '',
        note VARCHAR(255) NOT NULL DEFAULT '',
        unit_cost_minor INT NOT NULL DEFAULT 0,
        user_id INT NULL,
        reverses_id INT NULL,
        created_at VARCHAR(25) NOT NULL,
        FOREIGN KEY (item_id) REFERENCES inv_items(id) ON DELETE CASCADE,
        FOREIGN KEY (location_id) REFERENCES inv_locations(id) ON DELETE CASCADE,
        FOREIGN KEY (batch_id) REFERENCES inv_batches(id) ON DELETE SET NULL,
        FOREIGN KEY (reverses_id) REFERENCES inv_movements(id) ON DELETE SET NULL
    )");
    $db->run('CREATE INDEX IF NOT EXISTS ix_inv_movements_item ON inv_movements (item_id, location_id, id)');
    $db->run('CREATE INDEX IF NOT EXISTS ix_inv_movements_created ON inv_movements (created_at)');
    $db->run('CREATE INDEX IF NOT EXISTS ix_inv_movements_batch ON inv_movements (batch_id)');

    // A cache, rebuilt from the ledger — never the authority.
    $db->run("CREATE TABLE IF NOT EXISTS inv_stock_cache (
        id {$auto},
        item_id INT NOT NULL,
        location_id INT NOT NULL,
        quantity INT NOT NULL DEFAULT 0,
        updated_at VARCHAR(25) NOT NULL,
        FOREIGN KEY (item_id) REFERENCES inv_items(id) ON DELETE CASCADE,
        FOREIGN KEY (location_id) REFERENCES inv_locations(id) ON DELETE CASCADE
    )");
    $db->run('CREATE UNIQUE INDEX IF NOT EXISTS ux_inv_stock_cache ON inv_stock_cache (item_id, location_id)');
};
