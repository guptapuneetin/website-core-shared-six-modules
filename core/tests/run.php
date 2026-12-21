<?php

declare(strict_types=1);

/**
 * Run the test suite with plain PHP: `php tests/run.php [ClassName]`
 *
 * Where Composer is available, `vendor/bin/phpunit` runs the same test files and should be
 * preferred. This runner exists so the suite can also be run on a server that has PHP and
 * nothing else — the usual shared-hosting case these modules deploy onto.
 */

use PHPUnit\Framework\AssertionFailed;
use PHPUnit\Framework\SkippedTest;
use PHPUnit\Framework\TestCase;

$root = dirname(__DIR__);

// Real PHPUnit when it is installed; the shim otherwise.
if (is_file($root . '/vendor/autoload.php')) {
    require $root . '/vendor/autoload.php';
} else {
    require __DIR__ . '/shim/PHPUnit/Framework/TestCase.php';
    spl_autoload_register(static function (string $class) use ($root): void {
        foreach (['Platform\\Core\\Tests\\' => __DIR__, 'Platform\\Core\\' => $root . '/src'] as $prefix => $dir) {
            if (str_starts_with($class, $prefix)) {
                $file = $dir . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
                if (is_file($file)) {
                    require $file;
                }

                return;
            }
        }
    });
}

require __DIR__ . '/TestCase.php';

$only = $argv[1] ?? '';
$files = glob(__DIR__ . '/*Test.php') ?: [];
sort($files);

$passed = 0;
$failed = 0;
$skipped = 0;
/** @var list<string> $failures */
$failures = [];

foreach ($files as $file) {
    $class = 'Platform\\Core\\Tests\\' . basename($file, '.php');
    require_once $file;
    if (!class_exists($class) || ($only !== '' && !str_contains($class, $only))) {
        continue;
    }

    $reflection = new ReflectionClass($class);
    if ($reflection->isAbstract()) {
        continue;
    }

    foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        if (!str_starts_with($method->getName(), 'test')) {
            continue;
        }
        $name = $reflection->getShortName() . '::' . $method->getName();

        /** @var TestCase $test */
        $test = $reflection->newInstance();
        try {
            $test->runSetUp();
            $method->invoke($test);

            // A test that declared an expected exception and did not get one has failed,
            // even though nothing threw — otherwise "expectException" silently passes.
            $expected = $test->expectedException();
            if ($expected !== null) {
                throw new AssertionFailed("Expected {$expected} to be thrown, but nothing was.");
            }
            $passed++;
        } catch (SkippedTest $e) {
            $skipped++;
            echo "s";
            continue;
        } catch (AssertionFailed $e) {
            $failed++;
            $failures[] = $name . "\n    " . $e->getMessage();
            echo "F";
            continue;
        } catch (Throwable $e) {
            $expected = $test->expectedException();
            if ($expected !== null && $e instanceof $expected) {
                $passed++;
                echo ".";
                continue;
            }
            $failed++;
            $failures[] = $name . "\n    Unexpected " . get_class($e) . ': ' . $e->getMessage()
                . "\n    at " . $e->getFile() . ':' . $e->getLine();
            echo "E";
            continue;
        } finally {
            try {
                $test->runTearDown();
            } catch (Throwable) {
                // A failing tear-down must not mask the test's own result.
            }
        }
        echo ".";
    }
}

echo "\n\n";
foreach ($failures as $failure) {
    echo "FAILED  {$failure}\n\n";
}

printf(
    "%d test%s, %d assertion%s, %d failure%s%s\n",
    $passed + $failed,
    $passed + $failed === 1 ? '' : 's',
    TestCase::$assertions,
    TestCase::$assertions === 1 ? '' : 's',
    $failed,
    $failed === 1 ? '' : 's',
    $skipped > 0 ? ", {$skipped} skipped" : ''
);

exit($failed === 0 ? 0 : 1);
