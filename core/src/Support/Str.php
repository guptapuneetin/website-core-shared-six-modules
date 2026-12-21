<?php

declare(strict_types=1);

namespace Platform\Core\Support;

/** Small string helpers used across modules. */
final class Str
{
    /** Escape for HTML. The only correct default for anything rendered into a page. */
    public static function e(?string $value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * A URL-safe slug.
     *
     * Transliterates when intl is available so that "Café" becomes "cafe" rather than
     * "caf". Without intl the accented characters are dropped, which is worse but still
     * produces a usable slug rather than failing.
     */
    public static function slug(string $value, int $max = 80): string
    {
        $value = trim($value);
        if (function_exists('transliterator_transliterate')) {
            $t = transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', $value);
            if (is_string($t)) {
                $value = $t;
            }
        }
        $value = strtolower((string)preg_replace('/[^A-Za-z0-9]+/', '-', $value));
        $value = trim((string)preg_replace('/-+/', '-', $value), '-');
        if ($value === '') {
            return 'item';
        }
        if (strlen($value) <= $max) {
            return $value;
        }
        $cut = substr($value, 0, $max);
        $at = strrpos($cut, '-');

        // Cut on a word boundary when there is one, then stamp a short hash of the full
        // text so two long names cannot collapse onto the same slug.
        return ($at !== false && $at > 10 ? substr($cut, 0, $at) : $cut) . '-' . substr(sha1($value), 0, 6);
    }

    /** Trim to a length on a word boundary, adding an ellipsis when it had to cut. */
    public static function excerpt(string $value, int $max = 160): string
    {
        $value = trim((string)preg_replace('/\s+/u', ' ', strip_tags($value)));
        if (mb_strlen($value) <= $max) {
            return $value;
        }
        $cut = mb_substr($value, 0, $max - 1);
        $at = mb_strrpos($cut, ' ');

        return rtrim($at !== false && $at > 20 ? mb_substr($cut, 0, $at) : $cut, " ,;:.") . '…';
    }

    /**
     * The character used to escape wildcards in a LIKE pattern.
     *
     * Not a backslash. MySQL treats a backslash as an escape character inside the string
     * literal itself, so `ESCAPE '\\'` is a syntax error there, while SQLite reads the same
     * literal as one backslash and accepts it. An exclamation mark is literal on both, and a
     * search that silently matches the whole table because its escape clause was wrong looks
     * exactly like a search that works.
     */
    public const LIKE_ESCAPE = '!';

    /**
     * Escape the wildcards in a term going into a LIKE pattern.
     *
     * Without this, a customer named "100% Pure" matches every row, and `_` matches any
     * single character. Pair it with `LIKE ? ESCAPE '!'` — the escape clause is required,
     * because SQLite has no default escape character at all.
     */
    public static function escapeLike(string $term): string
    {
        return str_replace(
            [self::LIKE_ESCAPE, '%', '_'],
            [self::LIKE_ESCAPE . self::LIKE_ESCAPE, self::LIKE_ESCAPE . '%', self::LIKE_ESCAPE . '_'],
            $term
        );
    }

    /** A random, URL-safe identifier. Not a password and not a token: use random_bytes for those. */
    public static function reference(string $prefix = ''): string
    {
        return ($prefix !== '' ? $prefix . '-' : '') . strtoupper(bin2hex(random_bytes(4)));
    }
}
