<?php

declare(strict_types=1);

namespace Platform\Seo;

use Platform\Core\Database\Connection;
use Platform\Core\Support\Clock;

/**
 * Sitemap generation.
 *
 * The rule the whole class protects: **a sitemap lists only pages that can actually be
 * indexed.** Listing a page that returns 404, redirects, or carries `noindex` tells a crawler
 * the site does not know its own structure, and that costs more than the missing entry would.
 * `add()` refuses a `noindex` page rather than quietly including it.
 *
 * Caller-supplied URLs are escaped on output. A sitemap is XML, and an ampersand in a URL
 * breaks the document — which a crawler reports as a malformed sitemap and ignores entirely.
 */
final class Sitemap
{
    /** The limit in the sitemaps protocol: 50,000 URLs per file. */
    public const MAX_URLS = 50000;

    /** @var array<string,array{loc:string,lastmod:string,changefreq:string,priority:string}> */
    private array $urls = [];

    public function __construct(
        private readonly Connection $db,
        private readonly string $siteUrl,
        private readonly Clock $clock = new Clock(),
    ) {
    }

    /**
     * Add a page.
     *
     * Returns false when the page was refused, so a caller building from a loop can count
     * what was left out rather than assuming everything went in.
     */
    public function add(string $path, string $lastModified = '', string $changefreq = '', string $priority = ''): bool
    {
        $path = Meta::normalisePath($path);
        if ($this->siteUrl === '' || count($this->urls) >= self::MAX_URLS) {
            return false;
        }

        $stored = $this->db->first('SELECT robots, in_sitemap, changefreq, priority FROM seo_pages WHERE path = ?', [$path]);
        if ($stored !== null) {
            if ((int)$stored['in_sitemap'] === 0) {
                return false;
            }
            // A page marked noindex must not be listed: telling a crawler to index a page
            // that tells it not to is a contradiction it reports as an error.
            if (str_contains(strtolower((string)$stored['robots']), 'noindex')) {
                return false;
            }
            $changefreq = $changefreq !== '' ? $changefreq : (string)$stored['changefreq'];
            $priority = $priority !== '' ? $priority : (string)$stored['priority'];
        }

        // Keyed by path, so building from several sources cannot list one page twice.
        $this->urls[$path] = [
            'loc'        => rtrim($this->siteUrl, '/') . $path,
            'lastmod'    => self::date($lastModified),
            'changefreq' => in_array($changefreq, ['always', 'hourly', 'daily', 'weekly', 'monthly', 'yearly', 'never'], true)
                ? $changefreq : '',
            'priority'   => preg_match('/^(0(\.\d)?|1(\.0)?)$/', $priority) ? $priority : '',
        ];

        return true;
    }

    /** @param list<array<string,mixed>> $pages each with at least a 'path' */
    public function addMany(array $pages): int
    {
        $added = 0;
        foreach ($pages as $page) {
            if (!is_array($page) || !isset($page['path'])) {
                continue;
            }
            if ($this->add(
                (string)$page['path'],
                (string)($page['lastmod'] ?? $page['updated_at'] ?? ''),
                (string)($page['changefreq'] ?? ''),
                (string)($page['priority'] ?? '')
            )) {
                $added++;
            }
        }

        return $added;
    }

    public function count(): int
    {
        return count($this->urls);
    }

    /** Render the sitemap XML. */
    public function toXml(): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
             . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";

        foreach ($this->urls as $url) {
            // Escaped on output: an ampersand in a URL breaks the document, and a crawler
            // reports a malformed sitemap and ignores all of it.
            $xml .= '  <url>' . "\n"
                 . '    <loc>' . self::escape($url['loc']) . '</loc>' . "\n";
            foreach (['lastmod', 'changefreq', 'priority'] as $field) {
                if ($url[$field] !== '') {
                    $xml .= "    <{$field}>" . self::escape($url[$field]) . "</{$field}>\n";
                }
            }
            $xml .= '  </url>' . "\n";
        }

        return $xml . '</urlset>' . "\n";
    }

    /**
     * A robots.txt body.
     *
     * Two deliberate omissions:
     *
     * - **No `Disallow` for signed-in areas.** Blocking a path stops a crawler reading the
     *   `X-Robots-Tag: noindex` header on it, so the page can still be indexed from an
     *   inbound link and now cannot be told not to be. Serve `noindex` and leave the path
     *   crawlable.
     * - **No AI-crawler blocks by default.** Whether to allow them is the site owner's
     *   decision, and a default either way would be made silently on their behalf.
     *
     * @param list<string> $disallow paths to block — use for genuinely crawl-wasting paths
     * @param list<string> $blockedAgents user agents to block entirely, if the owner chooses
     */
    public function robotsTxt(array $disallow = [], array $blockedAgents = []): string
    {
        $lines = [];
        foreach ($blockedAgents as $agent) {
            $agent = trim((string)preg_replace('/[\r\n]/', '', $agent));
            if ($agent !== '') {
                $lines[] = 'User-agent: ' . $agent;
                $lines[] = 'Disallow: /';
                $lines[] = '';
            }
        }

        $lines[] = 'User-agent: *';
        foreach ($disallow as $path) {
            $path = Meta::normalisePath((string)$path);
            if ($path !== '/') {
                $lines[] = 'Disallow: ' . $path;
            }
        }
        $lines[] = 'Allow: /';
        if ($this->siteUrl !== '') {
            $lines[] = '';
            $lines[] = 'Sitemap: ' . rtrim($this->siteUrl, '/') . '/sitemap.xml';
        }

        return implode("\n", $lines) . "\n";
    }

    private static function date(string $value): string
    {
        $value = substr(trim($value), 0, 10);

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : '';
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }
}
