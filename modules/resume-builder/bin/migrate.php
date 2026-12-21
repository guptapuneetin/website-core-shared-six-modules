<?php

declare(strict_types=1);

/**
 * Apply this module's migrations: php bin/migrate.php [path/to/config.php]
 *
 * The core's own migrations are applied first, since the CRM's tables reference its users.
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
    http_response_code(403);
    exit("This script runs from the command line only.\n");
}

$configFile = $argv[1] ?? (__DIR__ . '/../config.php');

try {
    $app = App::boot($configFile);
    $applied = array_merge(
        $app->migrate('core', App::coreMigrations()),
        $app->migrate('resume-builder', __DIR__ . '/../migrations')
    );
} catch (Throwable $e) {
    fwrite(STDERR, 'Migration failed: ' . $e->getMessage() . "\n");
    exit(1);
}

echo $applied === []
    ? "Nothing to apply — the database is up to date.\n"
    : 'Applied ' . count($applied) . " migration(s):\n  - " . implode("\n  - ", $applied) . "\n";
