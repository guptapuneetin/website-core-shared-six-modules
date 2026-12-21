<?php

declare(strict_types=1);

namespace Platform\Core\Tests;

use Platform\Core\App;
use Platform\Core\Database\Migrator;
use RuntimeException;

final class MigratorTest extends TestCase
{
    public function testCoreMigrationsAreAppliedExactlyOnce(): void
    {
        $migrator = $this->app->migrator();
        // setUp already migrated; a second pass must apply nothing.
        self::assertSame([], $migrator->migrate('core', App::coreMigrations()));
        self::assertTrue($migrator->isUpToDate('core', App::coreMigrations()));
    }

    public function testTwoModulesDoNotCollideOnVersionNumbers(): void
    {
        $dir = $this->fixtureDir('mod-a', [
            '001_first.php' => 'CREATE TABLE IF NOT EXISTS mod_a (id INTEGER PRIMARY KEY)',
        ]);
        $other = $this->fixtureDir('mod-b', [
            '001_first.php' => 'CREATE TABLE IF NOT EXISTS mod_b (id INTEGER PRIMARY KEY)',
        ]);

        $migrator = $this->app->migrator();
        // Both ship a version 001. The ledger is keyed by (module, version), so the second
        // must not be treated as already applied.
        self::assertCount(1, $migrator->migrate('mod-a', $dir));
        self::assertCount(1, $migrator->migrate('mod-b', $other));
        self::assertTrue($this->db->tableExists('mod_a'));
        self::assertTrue($this->db->tableExists('mod_b'));
    }

    public function testDuplicateVersionInOneDirectoryIsAnError(): void
    {
        $dir = $this->fixtureDir('dupe', [
            '004_one.php' => 'CREATE TABLE IF NOT EXISTS d1 (id INTEGER PRIMARY KEY)',
            '004_two.php' => 'CREATE TABLE IF NOT EXISTS d2 (id INTEGER PRIMARY KEY)',
        ]);
        // Otherwise they apply in whatever order the filesystem returns them.
        $this->expectException(RuntimeException::class);
        $this->app->migrator()->discover($dir);
    }

    public function testUnnumberedFileIsRejected(): void
    {
        $dir = $this->fixtureDir('unnumbered', [
            'create_things.php' => 'CREATE TABLE IF NOT EXISTS t (id INTEGER PRIMARY KEY)',
        ]);
        $this->expectException(RuntimeException::class);
        $this->app->migrator()->discover($dir);
    }

    public function testMigrationsRunInNumericOrderNotAlphabetical(): void
    {
        $dir = $this->fixtureDir('order', [
            '002_second.php' => 'CREATE TABLE IF NOT EXISTS ord_2 (id INTEGER PRIMARY KEY)',
            '010_tenth.php'  => 'CREATE TABLE IF NOT EXISTS ord_10 (id INTEGER PRIMARY KEY)',
            '001_first.php'  => 'CREATE TABLE IF NOT EXISTS ord_1 (id INTEGER PRIMARY KEY)',
        ]);
        // Alphabetically "010" sorts before "002"; by version it must come last.
        $applied = $this->app->migrator()->migrate('order', $dir);
        self::assertSame(['001_first.php', '002_second.php', '010_tenth.php'], $applied);
    }

    public function testAFailingMigrationIsNotRecordedAsApplied(): void
    {
        $dir = sys_get_temp_dir() . '/pcore-fail-' . bin2hex(random_bytes(4));
        mkdir($dir, 0775, true);
        file_put_contents($dir . '/001_broken.php', '<?php return function ($db) { throw new RuntimeException("boom"); };');

        $migrator = $this->app->migrator();
        try {
            $migrator->migrate('broken', $dir);
            self::fail('Expected the migration to throw.');
        } catch (RuntimeException) {
            // expected
        }
        // It must be retried on the next deploy, not silently skipped.
        self::assertSame([], $migrator->appliedVersions('broken'));
        self::assertFalse($migrator->isUpToDate('broken', $dir));
    }

    public function testMissingDirectoryIsAnError(): void
    {
        $this->expectException(RuntimeException::class);
        $this->app->migrator()->migrate('nope', '/no/such/directory');
    }

    /** @param array<string,string> $files filename => a single SQL statement */
    private function fixtureDir(string $name, array $files): string
    {
        $dir = sys_get_temp_dir() . '/pcore-' . $name . '-' . bin2hex(random_bytes(4));
        mkdir($dir, 0775, true);
        foreach ($files as $file => $sql) {
            file_put_contents(
                $dir . '/' . $file,
                "<?php return function (\$db) { \$db->run(" . var_export($sql, true) . "); };"
            );
        }

        return $dir;
    }
}
