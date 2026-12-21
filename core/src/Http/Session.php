<?php

declare(strict_types=1);

namespace Platform\Core\Http;

/**
 * Session handling with cookie settings that are safe by default.
 *
 * Set before the session starts, because PHP ignores most of them afterwards:
 * - httponly, so a script on the page cannot read the session cookie
 * - samesite=Lax, which stops the cookie riding along with a cross-site POST while still
 *   allowing ordinary inbound links to keep someone signed in
 * - secure whenever the request arrived over HTTPS
 * - use_strict_mode, so a session id invented by an attacker is not adopted
 */
final class Session
{
    private static bool $started = false;

    public static function start(): void
    {
        if (self::$started || session_status() === PHP_SESSION_ACTIVE) {
            self::$started = true;

            return;
        }
        if (PHP_SAPI === 'cli') {
            // Tests and scripts have no cookies; an array stands in for the store.
            self::$started = true;
            if (!isset($_SESSION)) {
                $_SESSION = [];
            }

            return;
        }

        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'secure'   => self::isHttps(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
        self::$started = true;
    }

    /** Rotate the session id, keeping the contents. Call on sign-in and on sign-out. */
    public static function regenerate(): void
    {
        self::start();
        if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        self::start();

        return $_SESSION[$key] ?? $default;
    }

    public static function put(string $key, mixed $value): void
    {
        self::start();
        $_SESSION[$key] = $value;
    }

    public static function forget(string $key): void
    {
        self::start();
        unset($_SESSION[$key]);
    }

    /** Clear everything. Used on sign-out, where keeping anything is a mistake. */
    public static function destroy(): void
    {
        self::start();
        $_SESSION = [];
        if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        self::$started = false;
    }

    /** A message that survives exactly one redirect. */
    public static function flash(string $key, ?string $value = null): ?string
    {
        self::start();
        if ($value !== null) {
            $_SESSION['_flash'][$key] = $value;

            return null;
        }
        $out = $_SESSION['_flash'][$key] ?? null;
        unset($_SESSION['_flash'][$key]);

        return is_string($out) ? $out : null;
    }

    private static function isHttps(): bool
    {
        if (($_SERVER['HTTPS'] ?? '') !== '' && strtolower((string)$_SERVER['HTTPS']) !== 'off') {
            return true;
        }

        // Behind a reverse proxy the connection to PHP is plain HTTP, so the only signal is
        // this header. Trusted here because the platform is deployed behind the client's own
        // proxy or none at all; a public multi-tenant deployment should pin the proxy's IP.
        return strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    }
}
