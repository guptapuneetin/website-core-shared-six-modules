<?php

declare(strict_types=1);

namespace Platform\Core\Http;

/**
 * Routing by method and path pattern.
 *
 * Patterns use {name} for a segment: /customers/{id}. A match passes the Request and the
 * captured parameters to the handler. Routes are tried in the order they were added, so a
 * fixed path registered before a pattern wins over it — which is what lets /customers/new
 * sit alongside /customers/{id}.
 *
 * Deliberately small. A platform of this size does not need a routing DSL; it needs routes
 * a reader can follow and a 405 that is correct rather than a 404.
 */
final class Router
{
    /** @var list<array{method:string,regex:string,params:list<string>,handler:callable}> */
    private array $routes = [];

    /** @var callable(Request):Response|null */
    private $fallback = null;

    public function get(string $pattern, callable $handler): self
    {
        return $this->add('GET', $pattern, $handler);
    }

    public function post(string $pattern, callable $handler): self
    {
        return $this->add('POST', $pattern, $handler);
    }

    public function add(string $method, string $pattern, callable $handler): self
    {
        $params = [];
        $regex = preg_replace_callback(
            '/\{([a-z_][a-z0-9_]*)\}/i',
            function (array $m) use (&$params): string {
                $params[] = $m[1];

                return '([^/]+)';
            },
            '/' . trim($pattern, '/')
        );
        $this->routes[] = [
            'method'  => strtoupper($method),
            'regex'   => '#^' . $regex . '$#',
            'params'  => $params,
            'handler' => $handler,
        ];

        return $this;
    }

    /** What to serve when nothing matched. Without one, a 404 with a plain message. */
    public function fallback(callable $handler): self
    {
        $this->fallback = $handler;

        return $this;
    }

    public function dispatch(Request $request): Response
    {
        $pathMatched = false;

        foreach ($this->routes as $route) {
            if (!preg_match($route['regex'], $request->path, $m)) {
                continue;
            }
            if ($route['method'] !== $request->method) {
                // The path exists but not for this method. Remembered rather than returned
                // at once, because a later route may accept this method on the same path.
                $pathMatched = true;
                continue;
            }
            array_shift($m);
            $params = $route['params'] === []
                ? []
                : array_combine($route['params'], array_map('rawurldecode', $m));

            return ($route['handler'])($request, $params);
        }

        if ($pathMatched) {
            // 405, not 404: the difference matters to a client deciding whether to retry.
            return Response::text('Method not allowed', 405)->withHeader('Allow', 'GET, POST');
        }

        return $this->fallback !== null ? ($this->fallback)($request) : Response::notFound();
    }

    public function count(): int
    {
        return count($this->routes);
    }
}
