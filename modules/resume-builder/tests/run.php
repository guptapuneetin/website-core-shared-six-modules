<?php

declare(strict_types=1);

/**
 * Run the test suite with plain PHP: `php tests/run.php [ClassName]`
 *
 * See platform/core's runner for why this exists alongside PHPUnit: these modules deploy to
 * shared hosts that have PHP and no Composer, and a suite that cannot be run on the server
 * it is deployed to does not get run.
 */

use PHPUnit\Framework\AssertionFailed;
use PHPUnit\Framework\SkippedTest;
use PHPUnit\Framework\TestCase;

$root = dirname(__DIR__);

if (is_file($root . '/vendor/autoload.php')) {
    require $root . '/vendor/autoload.php';
} else {
    require __DIR__ . '/shim/PHPUnit/Framework/TestCase.php';

    // Without Composer, find platform/core as a sibling checkout — which is how it sits
    // during development of the suite of modules.
    $corePaths = [
        $root . '/vendor/platform/core/src',          // installed by Composer
        dirname($root, 2) . '/core/src',              // this repository's layout
        dirname($root) . '/platform-core/src',        // a sibling checkout
    ];
    spl_autoload_register(static function (string $class) use ($root, $corePaths): void {
        $map = ['Platform\\ResumeBuilder\\Tests\\' => __DIR__, 'Platform\\ResumeBuilder\\' => $root . '/src'];
        foreach ($map as $prefix => $dir) {
            if (str_starts_with($class, $prefix)) {
                $file = $dir . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
                if (is_file($file)) {
                    require $file;
                }

                return;
            }
        }
        if (str_starts_with($class, 'Platform\\Core\\')) {
            $relative = str_replace('\\', '/', substr($class, strlen('Platform\\Core\\'))) . '.php';
            foreach ($corePaths as $dir) {
                if (is_file($dir . '/' . $relative)) {
                    require $dir . '/' . $relative;

                    return;
                }
            }
        }
    });

    if (!class_exists(\Platform\Core\App::class)) {
        fwrite(STDERR, "platform/core was not found. Run composer install, or place it at ../../core.\n");
        exit(1);
    }
}

require __DIR__ . '/TestCase.php';

$only = $argv[1] ?? '';
$files = glob(__DIR__ . '/*Test.php') ?: [];
sort($files);

$passed = $failed = $skipped = 0;
$failures = [];

foreach ($files as $file) {
    $class = 'Platform\\ResumeBuilder\\Tests\\' . basename($file, '.php');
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
            if (($expected = $test->expectedException()) !== null) {
                throw new AssertionFailed("Expected {$expected} to be thrown, but nothing was.");
            }
            $passed++;
        } catch (SkippedTest) {
            $skipped++;
            echo 's';
            continue;
        } catch (AssertionFailed $e) {
            $failed++;
            $failures[] = $name . "\n    " . $e->getMessage();
            echo 'F';
            continue;
        } catch (Throwable $e) {
            $expected = $test->expectedException();
            if ($expected !== null && $e instanceof $expected) {
                $passed++;
                echo '.';
                continue;
            }
            $failed++;
            $failures[] = $name . "\n    Unexpected " . get_class($e) . ': ' . $e->getMessage()
                . "\n    at " . $e->getFile() . ':' . $e->getLine();
            echo 'E';
            continue;
        } finally {
            try {
                $test->runTearDown();
            } catch (Throwable) {
            }
        }
        echo '.';
    }
}

echo "\n\n";
foreach ($failures as $failure) {
    echo "FAILED  {$failure}\n\n";
}
printf(
    "%d tests, %d assertions, %d failures%s\n",
    $passed + $failed,
    TestCase::$assertions,
    $failed,
    $skipped > 0 ? ", {$skipped} skipped" : ''
);
exit($failed === 0 ? 0 : 1);
