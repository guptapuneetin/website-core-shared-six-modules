<?php

declare(strict_types=1);

namespace Platform\Core\Tests;

use RuntimeException;

final class ViewTest extends TestCase
{
    public function testRendersATemplate(): void
    {
        self::assertSame(
            "<p>Hello, Priya!</p>\n",
            $this->app->view()->render('greeting', ['name' => 'Priya'])
        );
    }

    public function testValuesAreEscapedByDefault(): void
    {
        // The whole reason $v exists: a template using it cannot inject script by accident.
        $html = $this->app->view()->render('greeting', ['name' => '<script>alert(1)</script>']);
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringContainsString('&lt;script&gt;', $html);
    }

    public function testQuotesAreEscapedSoAttributesCannotBeBrokenOut(): void
    {
        $html = $this->app->view()->render('greeting', ['name' => '" onmouseover="x']);
        self::assertStringNotContainsString('onmouseover="x"', $html);
        self::assertStringContainsString('&quot;', $html);
    }

    public function testATraversingTemplateNameIsRefused(): void
    {
        // A caller passing a request value must not be able to reach ../../config.php.
        $this->expectException(RuntimeException::class);
        $this->app->view()->render('../../config');
    }

    public function testAMissingTemplateIsAnError(): void
    {
        $this->expectException(RuntimeException::class);
        $this->app->view()->render('no-such-template');
    }

    public function testAThrowingTemplateDoesNotLeakItsHalfRenderedBuffer(): void
    {
        $dir = sys_get_temp_dir() . '/pcore-view-' . bin2hex(random_bytes(4));
        mkdir($dir, 0775, true);
        file_put_contents($dir . '/boom.php', "before<?php throw new RuntimeException('boom'); ?>after");

        $view = $this->app->view();
        $view->addPath($dir);
        $before = ob_get_level();
        try {
            $view->render('boom');
            self::fail('Expected the template to throw.');
        } catch (RuntimeException) {
            // The buffer must be discarded, or "before" ends up in the error response.
            self::assertSame($before, ob_get_level());
        }
    }
}
