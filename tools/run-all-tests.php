<?php

declare(strict_types=1);

/**
 * Run every package's test suite: `php tools/run-all-tests.php`
 *
 * Each package is run in its own process, because a shared process would let one package's
 * loaded classes or open database satisfy another's missing dependency — and the suite would
 * then pass here and fail for somebody installing that package alone.
 */

$root = __DIR__ . '/..';
$packages = array_merge(['core'], array_map(
    static fn(string $path): string => 'modules/' . basename($path),
    array_filter(glob($root . '/modules/*') ?: [], 'is_dir')
));
sort($packages);

$totalTests = 0;
$totalAssertions = 0;
$totalFailures = 0;
$failed = [];

foreach ($packages as $package) {
    $runner = $root . '/' . $package . '/tests/run.php';
    if (!is_file($runner)) {
        printf("%-24s no test runner\n", $package);
        continue;
    }

    exec(sprintf('cd %s && php tests/run.php 2>&1', escapeshellarg($root . '/' . $package)), $output, $status);
    $summary = trim((string)end($output));
    printf("%-24s %s\n", $package, $summary);

    if (preg_match('/^(\d+) tests?, (\d+) assertions?, (\d+) failures?/', $summary, $m)) {
        $totalTests += (int)$m[1];
        $totalAssertions += (int)$m[2];
        $totalFailures += (int)$m[3];
    }
    if ($status !== 0) {
        $failed[] = $package;
        // The failing detail, not just the count — a summary line alone sends somebody
        // hunting for which assertion broke.
        foreach ($output as $line) {
            if (str_starts_with($line, 'FAILED') || str_starts_with(trim($line), 'Expected')
                || str_starts_with(trim($line), 'Unexpected')) {
                echo '    ' . trim($line) . "\n";
            }
        }
    }
    $output = [];
}

echo str_repeat('-', 56) . "\n";
printf("%d tests, %d assertions, %d failures\n", $totalTests, $totalAssertions, $totalFailures);

if ($failed !== []) {
    echo "failing packages: " . implode(', ', $failed) . "\n";
    exit(1);
}
exit(0);
