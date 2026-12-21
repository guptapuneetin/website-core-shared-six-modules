<?php

declare(strict_types=1);

namespace Platform\Core\Database;

use RuntimeException;

/**
 * Applies numbered migrations once each, in order, and records what it did.
 *
 * Each module ships its own migrations directory and registers under its own name, so two
 * modules installed side by side cannot collide on version numbers: the ledger is keyed by
 * (module, version). That is the whole reason this is keyed rather than a single counter.
 *
 * A migration is a PHP file returning a callable that takes the Connection:
 *
 *     <?php return function (Platform\Core\Database\Connection $db): void {
 *         $db->run('CREATE TABLE IF NOT EXISTS widgets (id INTEGER PRIMARY KEY, name TEXT)');
 *     };
 *
 * Files are named `001_description.php`. The leading number is the version; the rest is for
 * humans. Migrations are never edited once released — a change is a new file — because an
 * edited migration does not re-run on an install that already applied it, so the two
 * installs silently diverge.
 */
final class Migrator
{
    public function __construct(private readonly Connection $db)
    {
        $this->ensureLedger();
    }

    private function ensureLedger(): void
    {
        $auto = $this->db->driver() === 'mysql'
            ? 'INT AUTO_INCREMENT PRIMARY KEY'
            : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $this->db->run(
            "CREATE TABLE IF NOT EXISTS platform_migrations (
                id {$auto},
                module VARCHAR(64) NOT NULL,
                version INT NOT NULL,
                name VARCHAR(191) NOT NULL,
                applied_at VARCHAR(25) NOT NULL
            )"
        );
        // Uniqueness is the real protection against applying a migration twice; without it
        // a concurrent second request could run the same file again.
        $this->db->ensureIndex('platform_migrations', 'ux_platform_migrations', ['module', 'version'], true);
    }

    /**
     * Apply every migration in $dir that this module has not applied yet.
     *
     * @return list<string> the names applied, in order
     */
    public function migrate(string $module, string $dir): array
    {
        if (!is_dir($dir)) {
            throw new RuntimeException("Migration directory not found: {$dir}");
        }
        $applied = $this->appliedVersions($module);
        $done = [];

        foreach ($this->discover($dir) as $version => $file) {
            if (isset($applied[$version])) {
                continue;
            }
            $migration = require $file;
            if (!is_callable($migration)) {
                throw new RuntimeException("Migration {$file} must return a callable.");
            }

            // Each migration runs in its own transaction. On SQLite that makes it
            // all-or-nothing: a failure half way leaves the database as it was and the
            // ledger unmarked.
            //
            // On MySQL it does not, because DDL commits implicitly — the schema change is
            // already committed before the ledger row is written, and no rollback can undo
            // it. That is a property of the engine, not something this class can fix, so
            // the design accommodates it instead: a migration that fails part way leaves
            // the ledger unmarked and is retried on the next run, which is safe because
            // every migration here is written to be re-runnable (CREATE TABLE IF NOT EXISTS,
            // ensureIndex). A migration that is not re-runnable must not be written.
            // Connection::hasTransactionalSchema() reports which case an install is in.
            $this->db->transaction(function (Connection $db) use ($migration, $module, $version, $file): void {
                $migration($db);
                $db->insert('platform_migrations', [
                    'module'     => $module,
                    'version'    => $version,
                    'name'       => basename($file),
                    'applied_at' => gmdate('Y-m-d\TH:i:s\Z'),
                ]);
            });

            $done[] = basename($file);
        }

        return $done;
    }

    /** Versions already applied for a module, as version => true. @return array<int,true> */
    public function appliedVersions(string $module): array
    {
        $out = [];
        foreach ($this->db->all('SELECT version FROM platform_migrations WHERE module = ?', [$module]) as $row) {
            $out[(int)$row['version']] = true;
        }

        return $out;
    }

    /**
     * Migration files in a directory, as version => path, ordered by version.
     *
     * A duplicate version is an error rather than a silent overwrite: two files numbered
     * 004 would otherwise apply in whichever order the filesystem returned them.
     *
     * @return array<int,string>
     */
    public function discover(string $dir): array
    {
        $files = glob(rtrim($dir, '/') . '/*.php') ?: [];
        $out = [];
        foreach ($files as $file) {
            if (!preg_match('/^(\d+)_/', basename($file), $m)) {
                throw new RuntimeException(
                    'Migration file names must start with a number, as in 001_create_users.php: ' . basename($file)
                );
            }
            $version = (int)$m[1];
            if (isset($out[$version])) {
                throw new RuntimeException(
                    "Two migrations share version {$version}: " . basename($out[$version]) . ' and ' . basename($file)
                );
            }
            $out[$version] = $file;
        }
        ksort($out);

        return $out;
    }

    /** True when every migration in $dir has been applied for $module. */
    public function isUpToDate(string $module, string $dir): bool
    {
        $applied = $this->appliedVersions($module);
        foreach (array_keys($this->discover($dir)) as $version) {
            if (!isset($applied[$version])) {
                return false;
            }
        }

        return true;
    }
}
