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
        // Off by default in SQLite, which turns every ON DELETE CASCADE into a no-op.
        self::assertSame(1, (int)$this->db->value('PRAGMA foreign_keys'));
    }

    public function testTableExistsSeesMigratedTables(): void
    {
        self::assertTrue($this->db->tableExists('users'));
        self::assertFalse($this->db->tableExists('widgets'));
    }
}
