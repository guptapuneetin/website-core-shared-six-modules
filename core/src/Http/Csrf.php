<?php

declare(strict_types=1);

namespace Platform\Core\Http;

/**
 * Per-session CSRF tokens.
 *
 * One token per session rather than one per form: simpler, and it survives a person
 * opening two tabs, which per-form tokens do not without extra bookkeeping. Compared with
 * hash_equals so a wrong token cannot be found a character at a time.
 */
final class Csrf
{
    private const KEY = '_platform_csrf';

    public static function token(): string
    {
        Session::start();
        if (!isset($_SESSION[self::KEY]) || !is_string($_SESSION[self::KEY])) {
            $_SESSION[self::KEY] = bin2hex(random_bytes(32));
        }

        return $_SESSION[self::KEY];
    }

    public static function check(?string $given): bool
    {
        Session::start();
        $expected = $_SESSION[self::KEY] ?? null;
        if (!is_string($expected) || $expected === '' || !is_string($given) || $given === '') {
            return false;
        }

        return hash_equals($expected, $given);
    }

    /** A hidden input for a form. */
    public static function field(): string
    {
        return '<input type="hidden" name="_csrf" value="' . htmlspecialchars(self::token(), ENT_QUOTES, 'UTF-8') . '">';
    }
}
