<?php

declare(strict_types=1);

namespace Platform\Core\Tests;

use PHPUnit\Framework\TestCase as BaseTestCase;
use Platform\Core\Http\Request;
use Platform\Core\Http\Response;
use Platform\Core\Http\Router;

final class RouterTest extends BaseTestCase
{
    private function request(string $method, string $path): Request
    {
        return new Request($method, $path);
    }

    public function testMatchesAFixedPath(): void
    {
        $router = (new Router())->get('/customers', fn() => Response::text('list'));
        self::assertSame('list', $router->dispatch($this->request('GET', '/customers'))->body());
    }

    public function testCapturesParameters(): void
    {
        $router = (new Router())->get('/customers/{id}', fn($req, $p) => Response::text($p['id']));
        self::assertSame('42', $router->dispatch($this->request('GET', '/customers/42'))->body());
    }

    public function testEarlierFixedRouteWinsOverALaterPattern(): void
    {
        // This ordering is what lets /customers/new coexist with /customers/{id}.
        $router = (new Router())
            ->get('/customers/new', fn() => Response::text('form'))
            ->get('/customers/{id}', fn($req, $p) => Response::text('show ' . $p['id']));

        self::assertSame('form', $router->dispatch($this->request('GET', '/customers/new'))->body());
        self::assertSame('show 7', $router->dispatch($this->request('GET', '/customers/7'))->body());
    }

    public function testKnownPathWithWrongMethodIs405NotNotFound(): void
    {
        // The difference matters to a client deciding whether to retry.
        $router = (new Router())->get('/customers', fn() => Response::text('list'));
        $response = $router->dispatch($this->request('POST', '/customers'));
        self::assertSame(405, $response->status());
        self::assertArrayHasKey('Allow', $response->headers());
    }

    public function testALaterRouteCanStillServeTheMethod(): void
    {
        // The 405 must not be returned before every route has been tried.
        $router = (new Router())
            ->get('/customers', fn() => Response::text('list'))
            ->post('/customers', fn() => Response::text('created'));
        self::assertSame('created', $router->dispatch($this->request('POST', '/customers'))->body());
    }

    public function testUnknownPathIs404(): void
    {
        $router = (new Router())->get('/customers', fn() => Response::text('list'));
        self::assertSame(404, $router->dispatch($this->request('GET', '/nothing'))->status());
    }

    public function testFallbackHandlesUnknownPaths(): void
    {
        $router = (new Router())->fallback(fn() => Response::text('custom', 404));
        self::assertSame('custom', $router->dispatch($this->request('GET', '/nothing'))->body());
    }

    public function testParameterIsUrlDecoded(): void
    {
        $router = (new Router())->get('/search/{term}', fn($req, $p) => Response::text($p['term']));
        self::assertSame('a b', $router->dispatch($this->request('GET', '/search/a%20b'))->body());
    }

    public function testAParameterDoesNotSwallowASlash(): void
    {
        // {id} matches one segment, so /customers/1/notes must not match /customers/{id}.
        $router = (new Router())->get('/customers/{id}', fn($req, $p) => Response::text($p['id']));
        self::assertSame(404, $router->dispatch($this->request('GET', '/customers/1/notes'))->status());
    }
}
