<?php

declare(strict_types=1);

namespace Platform\Core\Tests;

use RuntimeException;

final class ConnectionTest extends TestCase
{
    public function testInsertReturnsIdAndRowIsReadable(): void
    {
        $id = $this->db->insert('settings', ['key_name' => 'company', 'value' => 'Acme']);
        self::assertGreaterThan(0, $id);
        self::assertSame('Acme', $this->db->value('SELECT value FROM settings WHERE id = ?', [$id]));
    }

    public function testFirstReturnsNullRatherThanFalseWhenNothingMatches(): void
    {
        // Null, so a caller cannot confuse "no row" with a row of falsy values.
        self::assertNull($this->db->first('SELECT * FROM settings WHERE key_name = ?', ['absent']));
    }

    public function testUpdateWithoutWhereIsRefused(): void
    {
        $this->db->insert('settings', ['key_name' => 'a', 'value' => '1']);
        $this->db->insert('settings', ['key_name' => 'b', 'value' => '2']);

        // An update with no condition rewrites the whole table. It must be an error, not a
        // silent success.
        $this->expectException(RuntimeException::class);
        $this->db->update('settings', ['value' => 'x'], []);
    }

    public function testDeleteWithoutWhereIsRefused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->db->delete('settings', []);
    }

    public function testUnsafeIdentifierIsRefused(): void
    {
        // Identifiers cannot be bound as parameters, so they are pattern-checked instead.
        $this->expectException(RuntimeException::class);
        $this->db->insert('settings; DROP TABLE users', ['key_name' => 'x', 'value' => 'y']);
    }

    public function testUnsafeColumnNameIsRefused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->db->insert('settings', ['key_name" = "x' => 'y']);
    }

    public function testTransactionRollsBackOnThrow(): void
    {
        try {
            $this->db->transaction(function ($db): void {
                $db->insert('settings', ['key_name' => 'rolled', 'value' => 'back']);
                throw new RuntimeException('stop');
            });
        } catch (RuntimeException) {
            // expected
        }
        self::assertNull($this->db->first('SELECT * FROM settings WHERE key_name = ?', ['rolled']));
    }

    public function testNestedTransactionJoinsTheOuterOneAndCommitsOnce(): void
    {
        $this->db->transaction(function ($db): void {
            $db->insert('settings', ['key_name' => 'outer', 'value' => '1']);
            // Neither driver supports real nesting; a nested commit must not end the outer
            // transaction early, or the rest of the outer work would commit unguarded.
            $db->transaction(fn($d) => $d->insert('settings', ['key_name' => 'inner', 'value' => '2']));
            $db->insert('settings', ['key_name' => 'after', 'value' => '3']);
        });
        self::assertSame(3, (int)$this->db->value('SELECT COUNT(*) FROM settings'));
    }

    public function testForeignKeysAreEnabled(): void
    {
        // Off by default in SQLite, which turns every ON DELETE CASCADE into a no-op. The
        // check is engine-specific because PRAGMA is SQLite syntax; InnoDB enforces foreign
        // keys as standard, and the cascade tests in each module prove it on both.
        if ($this->db->driver() !== 'sqlite') {
            self::assertSame(
                1,
                (int)$this->db->value("SELECT @@foreign_key_checks")
            );

            return;
        }
        self::assertSame(1, (int)$this->db->value('PRAGMA foreign_keys'));
    }

    /** A scratch table with an indexable column — MySQL cannot index TEXT without a length. */
    private function scratchTable(): void
    {
        $this->db->run('CREATE TABLE IF NOT EXISTS ix_scratch (id INT, label VARCHAR(64))');
    }

    public function testEnsureIndexCreatesAnIndexAndIsSafeToRepeat(): void
    {
        // The reason this method exists: CREATE INDEX IF NOT EXISTS is SQLite syntax that
        // MySQL rejects outright, so a migration written that way cannot be applied there
        // at all. Running it twice must be a no-op on both engines.
        $this->scratchTable();
        $this->db->ensureIndex('ix_scratch', 'ix_scratch_label', ['label']);
        self::assertTrue($this->db->indexExists('ix_scratch', 'ix_scratch_label'));

        $this->db->ensureIndex('ix_scratch', 'ix_scratch_label', ['label']);
        self::assertTrue($this->db->indexExists('ix_scratch', 'ix_scratch_label'));
    }

    public function testEnsureIndexCanEnforceUniqueness(): void
    {
        $this->scratchTable();
        $this->db->insert('ix_scratch', ['id' => 1, 'label' => 'one']);
        $this->db->ensureIndex('ix_scratch', 'ux_scratch_label', ['label'], true);

        $this->expectException(\PDOException::class);
        $this->db->insert('ix_scratch', ['id' => 2, 'label' => 'one']);
    }

    public function testEnsureIndexRefusesAnUnsafeName(): void
    {
        $this->expectException(RuntimeException::class);
        $this->db->ensureIndex('settings', 'ix; DROP TABLE users', ['value']);
    }

    public function testEnsureIndexRefusesWithNoColumns(): void
    {
        $this->expectException(RuntimeException::class);
        $this->db->ensureIndex('settings', 'ix_nothing', []);
    }

    public function testTheMigrationsLedgerIndexExistsOnBothEngines(): void
    {
        // The first thing the Migrator creates, and the statement that failed on MySQL
        // before this was portable.
        self::assertTrue($this->db->indexExists('platform_migrations', 'ux_platform_migrations'));
    }

    public function testATransactionContainingSchemaChangesCommitsCleanly(): void
    {
        // MySQL commits the open transaction implicitly as soon as DDL runs, so by the time
        // the closure returns there is nothing left to commit. An unguarded commit() throws
        // "There is no active transaction" and fails work that actually succeeded — which is
        // what every migration does, so on MySQL nothing could be installed at all.
        $this->db->transaction(function ($db): void {
            $db->run('CREATE TABLE IF NOT EXISTS tx_schema_check (id INT)');
            $db->ensureIndex('tx_schema_check', 'ix_tx_schema_check', ['id']);
        });

        self::assertTrue($this->db->tableExists('tx_schema_check'));
    }

    public function testTheDriverReportsWhetherSchemaChangesCanBeRolledBack(): void
    {
        // Worth asking before assuming a migration is all-or-nothing: on MySQL it is not.
        self::assertSame($this->db->driver() === 'sqlite', $this->db->hasTransactionalSchema());
    }

    public function testTableExistsSeesMigratedTables(): void
    {
        self::assertTrue($this->db->tableExists('users'));
        self::assertFalse($this->db->tableExists('widgets'));
    }
}
