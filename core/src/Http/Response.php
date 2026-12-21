<?php

declare(strict_types=1);

namespace Platform\Core\Http;

/**
 * A response, built then sent.
 *
 * Built rather than echoed as it goes, so a handler can change its mind — add a header,
 * redirect instead — without the output already having left. It also makes a handler's
 * result something a test can assert against.
 */
final class Response
{
    /** @param array<string,string> $headers */
    private function __construct(
        private string $body = '',
        private int $status = 200,
        private array $headers = [],
    ) {
    }

    public static function html(string $body, int $status = 200): self
    {
        return new self($body, $status, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    public static function text(string $body, int $status = 200): self
    {
        return new self($body, $status, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    /** @param array<string,mixed>|list<mixed> $data */
    public static function json(array $data, int $status = 200): self
    {
        return new self(
            (string)json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            $status,
            ['Content-Type' => 'application/json; charset=UTF-8']
        );
    }

    public static function redirect(string $to, int $status = 302): self
    {
        // A newline in a Location value would let a caller add headers of its own.
        return new self('', $status, ['Location' => (string)preg_replace('/[\r\n]/', '', $to)]);
    }

    public static function notFound(string $body = 'Not found'): self
    {
        return self::html($body, 404);
    }

    public function withHeader(string $name, string $value): self
    {
        $clone = clone $this;
        $clone->headers[$name] = (string)preg_replace('/[\r\n]/', '', $value);

        return $clone;
    }

    /** Keep this page out of search results. For anything behind a sign-in. */
    public function noIndex(): self
    {
        return $this->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    public function status(): int
    {
        return $this->status;
    }

    public function body(): string
    {
        return $this->body;
    }

    /** @return array<string,string> */
    public function headers(): array
    {
        return $this->headers;
    }

    public function send(): void
    {
        if (!headers_sent()) {
            http_response_code($this->status);
            foreach ($this->securityHeaders() + $this->headers as $name => $value) {
                header($name . ': ' . $value, true);
            }
        }
        echo $this->body;
    }

    /**
     * Headers every response carries unless it sets them itself.
     *
     * No Content-Security-Policy here: a useful policy depends on what the install's pages
     * actually load, and a wrong one either breaks the site or is so permissive it does
     * nothing. Each module sets its own; the installation notes say so.
     *
     * @return array<string,string>
     */
    private function securityHeaders(): array
    {
        return [
            // Stops a browser from guessing that an uploaded .txt is really HTML.
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options'        => 'SAMEORIGIN',
            'Referrer-Policy'        => 'strict-origin-when-cross-origin',
        ];
    }
}
