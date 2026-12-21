<?php

declare(strict_types=1);

namespace Platform\Careers;

use Platform\Core\Database\Connection;
use Platform\Core\Support\Clock;
use Platform\Core\Support\Str;

/**
 * Openings advertised elsewhere, aggregated for the careers page.
 *
 * Two safeguards shape this class, both learned the expensive way:
 *
 * 1. **A feed that yields nothing usable does not replace what is already published.** The
 *    source being down, renamed or reformatted is indistinguishable, from here, from "there
 *    are no jobs today" — and the second reading empties the page. `replaceSource()` refuses
 *    an empty result and says so, leaving yesterday's rows in place.
 * 2. **The refresh is scoped to one source.** Replacing everything would mean one feed's
 *    failure wiping another's rows.
 *
 * Every row must carry an `apply_url`: an aggregated listing with nowhere to send people is
 * a dead end that wastes the reader's time, and it is also where a careless feed import
 * starts injecting links.
 */
final class OpeningsFeed
{
    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock = new Clock(),
    ) {
    }

    /**
     * Replace one source's openings with a fresh set.
     *
     * @param list<array<string,mixed>> $rows
     * @return array{0:int,1:array<string,string>} how many were stored, and any error
     */
    public function replaceSource(string $sourceKey, array $rows): array
    {
        $sourceKey = trim($sourceKey);
        if ($sourceKey === '') {
            return [0, ['source_key' => 'Name the source this batch came from.']];
        }

        $clean = [];
        foreach ($rows as $row) {
            $prepared = $this->prepare($sourceKey, is_array($row) ? $row : []);
            if ($prepared !== null) {
                $clean[] = $prepared;
            }
        }

        if ($clean === []) {
            // A source being down, renamed or reformatted looks exactly like "no jobs today"
            // from here, and the second reading empties the page.
            return [0, ['rows' => sprintf(
                'The feed "%s" produced no usable openings, so the published list was left as it was.',
                $sourceKey
            )]];
        }

        return [$this->db->transaction(function (Connection $db) use ($sourceKey, $clean): int {
            // Scoped to this source: replacing everything would let one feed's failure wipe
            // another's rows.
            $db->delete('cr_openings', ['source_key' => $sourceKey]);
            $stored = 0;
            foreach ($clean as $row) {
                // A slug can collide with one from another source; the later row is skipped
                // rather than failing the whole refresh for a duplicate advertisement.
                if ($db->value('SELECT 1 FROM cr_openings WHERE slug = ?', [$row['slug']]) !== null) {
                    continue;
                }
                $db->insert('cr_openings', $row);
                $stored++;
            }

            return $stored;
        }), []];
    }

    /**
     * Published openings, soonest closing first.
     *
     * Expired rows are excluded in the query rather than left to the caller: an expired
     * advertisement on a careers page is worse than a shorter list.
     *
     * @return list<array<string,mixed>>
     */
    public function current(int $limit = 50): array
    {
        return $this->db->all(
            "SELECT * FROM cr_openings
             WHERE closes_on IS NULL OR closes_on >= ?
             ORDER BY COALESCE(closes_on, '9999-12-31'), title
             LIMIT " . max(1, min(200, $limit)),
            [$this->clock->today()]
        );
    }

    /** @return array<string,mixed>|null */
    public function find(string $slug): ?array
    {
        return $this->db->first('SELECT * FROM cr_openings WHERE slug = ?', [trim($slug)]);
    }

    public function count(string $sourceKey = ''): int
    {
        if ($sourceKey !== '') {
            return (int)$this->db->value('SELECT COUNT(*) FROM cr_openings WHERE source_key = ?', [$sourceKey]);
        }

        return (int)$this->db->value('SELECT COUNT(*) FROM cr_openings');
    }

    /** When each source last produced rows. @return array<string,string> */
    public function lastFetched(): array
    {
        $out = [];
        foreach ($this->db->all(
            'SELECT source_key, MAX(fetched_at) AS at FROM cr_openings GROUP BY source_key'
        ) as $row) {
            $out[(string)$row['source_key']] = (string)$row['at'];
        }

        return $out;
    }

    /** Remove expired rows. Safe to run at any time; the feed refresh replaces them anyway. */
    public function pruneExpired(): int
    {
        return $this->db->run(
            'DELETE FROM cr_openings WHERE closes_on IS NOT NULL AND closes_on < ?',
            [$this->clock->today()]
        )->rowCount();
    }

    /**
     * Validate and normalise one feed row, or null when it is unusable.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>|null
     */
    private function prepare(string $sourceKey, array $row): ?array
    {
        $title = self::text($row['title'] ?? '', 191);
        $applyUrl = trim((string)($row['apply_url'] ?? $row['url'] ?? ''));

        if ($title === '') {
            return null;
        }
        // http(s) only, and validated: a feed is third-party content, and this field becomes
        // a link on a page the organisation's name is on.
        if (!preg_match('#^https?://#i', $applyUrl) || !filter_var($applyUrl, FILTER_VALIDATE_URL)) {
            return null;
        }

        $employer = self::text($row['employer'] ?? '', 191);
        $closesOn = substr(trim((string)($row['closes_on'] ?? '')), 0, 10);
        if ($closesOn !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $closesOn)) {
            // A date we cannot read is dropped rather than guessed: a wrong closing date
            // either hides a live job or advertises a dead one.
            $closesOn = '';
        }

        return [
            'source_key'  => mb_substr($sourceKey, 0, 64),
            'external_id' => self::text($row['external_id'] ?? $row['id'] ?? '', 191),
            'slug'        => Str::slug($title . ' ' . $employer, 200),
            'title'       => $title,
            'employer'    => $employer,
            'location'    => self::text($row['location'] ?? '', 191),
            'summary'     => self::text($row['summary'] ?? $row['description'] ?? '', 1000),
            'apply_url'   => mb_substr($applyUrl, 0, 500),
            'closes_on'   => $closesOn !== '' ? $closesOn : null,
            'fetched_at'  => $this->clock->now(),
        ];
    }

    private static function text(mixed $value, int $max): string
    {
        $value = is_scalar($value) ? (string)$value : '';

        return mb_substr(trim((string)preg_replace('/\s+/u', ' ', strip_tags($value))), 0, $max);
    }
}
