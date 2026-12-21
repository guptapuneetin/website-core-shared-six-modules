<?php

declare(strict_types=1);

/**
 * Apply pending migrations from the command line.
 *
 *   php bin/migrate.php [path/to/config.php] [module] [migrations-dir]
 *
 * Deliberately a command, not a web route: migrations should run once, as part of a
 * deployment, under someone's eye — not whenever a visitor happens to load a page while the
 * code is half-updated.
 */

use Platform\Core\App;

$autoload = null;
foreach ([__DIR__ . '/../vendor/autoload.php', __DIR__ . '/../../../autoload.php'] as $candidate) {
    if (is_file($candidate)) {
        $autoload = $candidate;
        break;
    }
}
if ($autoload === null) {
    fwrite(STDERR, "Dependencies are not installed. Run: composer install\n");
    exit(1);
}
require $autoload;

if (PHP_SAPI !== 'cli') {
    // Reachable over the web only if someone puts bin/ inside the web root, which this
    // refuses to reward.
    http_response_code(403);
    exit("This script runs from the command line only.\n");
}

$configFile = $argv[1] ?? (__DIR__ . '/../config.php');
$module     = $argv[2] ?? 'core';
$dir        = $argv[3] ?? App::coreMigrations();

try {
    $app = App::boot($configFile);
    $applied = $app->migrate($module, $dir);
} catch (Throwable $e) {
    fwrite(STDERR, 'Migration failed: ' . $e->getMessage() . "\n");
    exit(1);
}

if ($applied === []) {
    echo "Nothing to apply — {$module} is up to date.\n";
    exit(0);
}
echo "Applied " . count($applied) . " migration(s) for {$module}:\n";
foreach ($applied as $name) {
    echo "  - {$name}\n";
}
