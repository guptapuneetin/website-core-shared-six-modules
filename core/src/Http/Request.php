<?php

declare(strict_types=1);

namespace Platform\Core\Http;

/**
 * One HTTP request, read once from the superglobals.
 *
 * Reading them once, here, is what lets the rest of the code be tested: a test constructs a
 * Request instead of writing to $_POST. It also means there is one place where input is
 * known to be untrusted, rather than every file that touches $_GET.
 */
final class Request
{
    /**
     * @param array<string,mixed> $query
     * @param array<string,mixed> $post
     * @param array<string,mixed> $server
     * @param array<string,mixed> $files
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        private readonly array $query = [],
        private readonly array $post = [],
        private readonly array $server = [],
        private readonly array $files = [],
    ) {
    }

    public static function capture(): self
    {
        $uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
        $path = (string)(parse_url($uri, PHP_URL_PATH) ?: '/');

        return new self(
            strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')),
            '/' . trim(rawurldecode($path), '/'),
            $_GET,
            $_POST,
            $_SERVER,
            $_FILES
        );
    }

    /** A query parameter, as a trimmed string. */
    public function query(string $key, string $default = ''): string
    {
        $v = $this->query[$key] ?? $default;

        return is_scalar($v) ? trim((string)$v) : $default;
    }

    /** A posted field, as a trimmed string. */
    public function input(string $key, string $default = ''): string
    {
        $v = $this->post[$key] ?? $default;

        return is_scalar($v) ? trim((string)$v) : $default;
    }

    /** A posted field kept as it was typed — for a password or anything whitespace matters in. */
    public function raw(string $key, string $default = ''): string
    {
        $v = $this->post[$key] ?? $default;

        return is_scalar($v) ? (string)$v : $default;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->post) || array_key_exists($key, $this->query);
    }

    public function isPost(): bool
    {
        return $this->method === 'POST';
    }

    /** @return array<string,mixed> */
    public function all(): array
    {
        return $this->post + $this->query;
    }

    /** @return array<string,mixed>|null */
    public function file(string $key): ?array
    {
        $f = $this->files[$key] ?? null;

        return is_array($f) ? $f : null;
    }

    public function header(string $name): string
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));

        return (string)($this->server[$key] ?? '');
    }

    public function wantsJson(): bool
    {
        return str_contains($this->header('Accept'), 'application/json')
            || $this->header('X-Requested-With') === 'XMLHttpRequest';
    }

    /**
     * The client's IP address.
     *
     * X-Forwarded-For is taken only when a trusted proxy is configured, and only its first
     * entry: the header is a list a client can prepend to, so the rest is attacker-supplied.
     * With no configured proxy the connecting address is used, which is the only value that
     * cannot be forged.
     *
     * @param list<string> $trustedProxies
     */
    public function ip(array $trustedProxies = []): string
    {
        $remote = (string)($this->server['REMOTE_ADDR'] ?? '');
        if ($trustedProxies !== [] && in_array($remote, $trustedProxies, true)) {
            $forwarded = trim(explode(',', $this->header('X-Forwarded-For'))[0] ?? '');
            if (filter_var($forwarded, FILTER_VALIDATE_IP)) {
                return $forwarded;
            }
        }

        return $remote;
    }

    public function userAgent(): string
    {
        return mb_substr($this->header('User-Agent'), 0, 255);
    }
}
