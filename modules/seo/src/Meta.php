<?php

declare(strict_types=1);

namespace Platform\Seo;

use Platform\Core\Database\Connection;
use Platform\Core\Support\Clock;
use Platform\Core\Support\Str;

/**
 * Page metadata: titles, descriptions, canonicals and robots directives.
 *
 * Overrides are stored; everything else is generated from what the page already knows. A row
 * per page goes stale the moment a page is renamed, and then nobody can tell an intentional
 * title from a leftover one.
 *
 * Lengths are advisory, not enforced by truncation. Cutting a title at 60 characters
 * produces "Anti-CD3 Monoclonal Antibody — Research Grade Reag", which is worse than a long
 * title; `problems()` reports it instead and lets a person decide.
 */
final class Meta
{
    /** What search results actually display, give or take. Guidance, not a limit. */
    public const TITLE_IDEAL_MAX = 60;
    public const DESCRIPTION_IDEAL_MIN = 70;
    public const DESCRIPTION_IDEAL_MAX = 160;

    public function __construct(
        private readonly Connection $db,
        private readonly string $siteUrl = '',
        private readonly string $siteName = '',
        private readonly Clock $clock = new Clock(),
    ) {
    }

    /**
     * The metadata for a path: the stored override where there is one, otherwise generated.
     *
     * @param array<string,mixed> $fallback what the page knows about itself
     * @return array{title:string,description:string,canonical:string,robots:string}
     */
    public function forPath(string $path, array $fallback = []): array
    {
        $path = self::normalisePath($path);
        $stored = $this->db->first('SELECT * FROM seo_pages WHERE path = ?', [$path]);

        $title = (string)($stored['title'] ?? '');
        if ($title === '') {
            $title = self::text($fallback['title'] ?? '', 255);
            // The site name is appended only when it is not already there — "Acme — Acme" is
            // the commonest title bug there is.
            if ($title !== '' && $this->siteName !== '' && !str_contains($title, $this->siteName)) {
                $title .= ' — ' . $this->siteName;
            }
        }

        $description = (string)($stored['description'] ?? '');
        if ($description === '') {
            $description = Str::excerpt(
                (string)($fallback['description'] ?? $fallback['body'] ?? ''),
                self::DESCRIPTION_IDEAL_MAX
            );
        }

        $canonical = (string)($stored['canonical'] ?? '');
        if ($canonical === '') {
            $canonical = $this->absolute($path);
        }

        return [
            'title'       => $title !== '' ? $title : $this->siteName,
            'description' => $description,
            'canonical'   => $canonical,
            'robots'      => (string)($stored['robots'] ?? ''),
        ];
    }

    /**
     * Set or clear overrides for a path.
     *
     * An empty string clears an override rather than storing a blank, so "remove my custom
     * title" and "set my title to nothing" cannot be confused.
     *
     * @param array<string,mixed> $values
     * @return array<string,string> errors; empty on success
     */
    public function set(string $path, array $values): array
    {
        $path = self::normalisePath($path);
        if ($path === '') {
            return ['path' => 'Give the page path, starting with a slash.'];
        }
        if (isset($values['robots']) && !self::validRobots((string)$values['robots'])) {
            return ['robots' => 'Use directives such as "noindex, nofollow".'];
        }
        if (isset($values['canonical']) && (string)$values['canonical'] !== ''
            && !filter_var((string)$values['canonical'], FILTER_VALIDATE_URL)) {
            return ['canonical' => 'A canonical must be a full URL.'];
        }

        $row = [
            'title'       => self::text($values['title'] ?? '', 255),
            'description' => self::text($values['description'] ?? '', 500),
            'canonical'   => trim((string)($values['canonical'] ?? '')),
            'robots'      => trim((string)($values['robots'] ?? '')),
            'priority'    => trim((string)($values['priority'] ?? '')),
            'changefreq'  => trim((string)($values['changefreq'] ?? '')),
            'in_sitemap'  => array_key_exists('in_sitemap', $values) ? (!empty($values['in_sitemap']) ? 1 : 0) : 1,
            'updated_at'  => $this->clock->now(),
        ];

        $existing = $this->db->first('SELECT id FROM seo_pages WHERE path = ?', [$path]);
        if ($existing !== null) {
            $this->db->update('seo_pages', $row, ['id' => (int)$existing['id']]);
        } else {
            $this->db->insert('seo_pages', $row + ['path' => $path]);
        }

        return [];
    }

    /**
     * What is wrong with a page's metadata, as specific advice.
     *
     * Reported rather than fixed. Truncating a title produces "Anti-CD3 Monoclonal Antibody
     * — Research Grade Reag", which is worse than a long title, and a generated description
     * is usually worse than none at all.
     *
     * @param array{title:string,description:string,canonical:string,robots:string} $meta
     * @return list<string>
     */
    public function problems(array $meta): array
    {
        $problems = [];
        $title = $meta['title'];
        $description = $meta['description'];

        if (trim($title) === '') {
            $problems[] = 'The page has no title.';
        } elseif (mb_strlen($title) > self::TITLE_IDEAL_MAX) {
            $problems[] = sprintf(
                'The title is %d characters; search results show about %d, so the end will be cut.',
                mb_strlen($title),
                self::TITLE_IDEAL_MAX
            );
        }

        if (trim($description) === '') {
            $problems[] = 'The page has no description, so search engines will quote an arbitrary line from it.';
        } elseif (mb_strlen($description) < self::DESCRIPTION_IDEAL_MIN) {
            $problems[] = sprintf(
                'The description is %d characters; under %d rarely says enough to earn a click.',
                mb_strlen($description),
                self::DESCRIPTION_IDEAL_MIN
            );
        } elseif (mb_strlen($description) > self::DESCRIPTION_IDEAL_MAX) {
            $problems[] = sprintf(
                'The description is %d characters; about %d is displayed.',
                mb_strlen($description),
                self::DESCRIPTION_IDEAL_MAX
            );
        }

        if ($meta['canonical'] === '') {
            $problems[] = 'The page has no canonical URL, so parameterised versions of it compete with each other.';
        }

        return $problems;
    }

    /** @return list<array<string,mixed>> */
    public function overrides(): array
    {
        return $this->db->all('SELECT * FROM seo_pages ORDER BY path');
    }

    public function absolute(string $path): string
    {
        if ($this->siteUrl === '') {
            return '';
        }

        return rtrim($this->siteUrl, '/') . self::normalisePath($path);
    }

    public static function normalisePath(string $path): string
    {
        $path = trim($path);
        if ($path === '' || $path === '/') {
            return '/';
        }
        // Query strings and fragments are not part of a page's identity for this purpose,
        // and keeping them would create a row per parameter combination.
        $path = (string)(parse_url($path, PHP_URL_PATH) ?: '/');

        return '/' . trim($path, '/');
    }

    private static function validRobots(string $robots): bool
    {
        if (trim($robots) === '') {
            return true;
        }
        foreach (array_map('trim', explode(',', strtolower($robots))) as $directive) {
            if (!in_array($directive, [
                'index', 'noindex', 'follow', 'nofollow', 'none', 'all',
                'noarchive', 'nosnippet', 'noimageindex', 'notranslate',
            ], true)) {
                return false;
            }
        }

        return true;
    }

    private static function text(mixed $value, int $max): string
    {
        $value = is_scalar($value) ? (string)$value : '';

        return mb_substr(trim((string)preg_replace('/\s+/u', ' ', strip_tags($value))), 0, $max);
    }
}
