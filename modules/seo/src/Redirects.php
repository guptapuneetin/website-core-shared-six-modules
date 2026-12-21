<?php

declare(strict_types=1);

namespace Platform\Seo;

use Platform\Core\Database\Connection;
use Platform\Core\Support\Clock;

/**
 * Redirects for renamed or retired pages.
 *
 * A renamed page without a redirect loses whatever standing the old URL had, and every link
 * to it anywhere becomes a 404. The redirect is the cheap part; noticing it was needed is
 * the hard part, which is why `hits` is recorded — it shows which redirects are still
 * earning their place and which never fired.
 *
 * Chains and loops are refused at the point of creation, not followed at request time. A
 * loop is an infinite redirect in a browser, and a chain costs the visitor a round trip for
 * every hop.
 */
final class Redirects
{
    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock = new Clock(),
    ) {
    }

    /**
     * @return array<string,string> errors; empty on success
     */
    public function add(string $from, string $to, int $status = 301): array
    {
        $from = Meta::normalisePath($from);
        $to = trim($to);
        $isExternal = (bool)preg_match('#^https?://#i', $to);

        // A destination carrying any other scheme is refused rather than normalised. Without
        // this, "javascript:alert(1)" parses as a path and is stored as "/alert(1)" — not
        // dangerous, but a silent rewrite of what the caller asked for, so nobody discovers
        // the mistake until the redirect goes somewhere that does not exist.
        if (!$isExternal && preg_match('#^[a-z][a-z0-9+.-]*:#i', $to)) {
            return ['to_path' => 'A destination is either a path on this site or a full http(s) URL.'];
        }
        if (!$isExternal) {
            $to = Meta::normalisePath($to);
        }

        if ($from === '/' ) {
            return ['from_path' => 'The home page cannot be redirected from here.'];
        }
        if ($to === '' || $to === $from) {
            // A redirect to itself is an immediate loop.
            return ['to_path' => 'Give a different destination.'];
        }
        if (!in_array($status, [301, 302, 307, 308], true)) {
            return ['status' => 'Use 301, 302, 307 or 308.'];
        }
        if ($isExternal && !filter_var($to, FILTER_VALIDATE_URL)) {
            return ['to_path' => 'That is not a valid URL.'];
        }
        if (!$isExternal && $this->wouldLoop($from, $to)) {
            // Following A→B→A in a browser is an infinite redirect; the visitor sees an error
            // page and the crawler drops both URLs.
            return ['to_path' => 'That would create a redirect loop.'];
        }

        $existing = $this->db->first('SELECT id FROM seo_redirects WHERE from_path = ?', [$from]);
        if ($existing !== null) {
            $this->db->update('seo_redirects', ['to_path' => $to, 'status' => $status], ['id' => (int)$existing['id']]);

            return [];
        }

        $this->db->insert('seo_redirects', [
            'from_path'  => $from,
            'to_path'    => $to,
            'status'     => $status,
            'created_at' => $this->clock->now(),
        ]);

        return [];
    }

    /**
     * Resolve a path, following any chain to its end.
     *
     * Chains are prevented at creation, but one can still arise from a direct database edit
     * or an import, so the resolution is bounded and a loop returns null rather than hanging.
     *
     * @return array{to:string,status:int}|null
     */
    public function resolve(string $path): ?array
    {
        $path = Meta::normalisePath($path);
        $seen = [];
        $status = 301;
        $current = $path;

        for ($hop = 0; $hop < 10; $hop++) {
            if (isset($seen[$current])) {
                return null;
            }
            $seen[$current] = true;
            $row = $this->db->first('SELECT * FROM seo_redirects WHERE from_path = ?', [$current]);
            if ($row === null) {
                // Only a redirect if we moved at least once.
                return $current === $path ? null : ['to' => $current, 'status' => $status];
            }
            $status = (int)$row['status'];
            $current = (string)$row['to_path'];
            if (preg_match('#^https?://#i', $current)) {
                return ['to' => $current, 'status' => $status];
            }
        }

        return null;
    }

    /** Record that a redirect was used. Call when serving it. */
    public function recordHit(string $from): void
    {
        $from = Meta::normalisePath($from);
        $this->db->run(
            'UPDATE seo_redirects SET hits = hits + 1, last_hit_at = ? WHERE from_path = ?',
            [$this->clock->now(), $from]
        );
    }

    /** @return list<array<string,mixed>> */
    public function all(): array
    {
        return $this->db->all('SELECT * FROM seo_redirects ORDER BY hits DESC, from_path');
    }

    /**
     * Redirects that have never been used.
     *
     * Not deleted automatically — a redirect for a seasonal page may be dormant for months —
     * but worth reviewing, because a redirect table only ever grows.
     *
     * @return list<array<string,mixed>>
     */
    public function unused(): array
    {
        return $this->db->all('SELECT * FROM seo_redirects WHERE hits = 0 ORDER BY created_at');
    }

    public function remove(string $from): bool
    {
        return $this->db->delete('seo_redirects', ['from_path' => Meta::normalisePath($from)]) > 0;
    }

    /** Whether adding $from → $to would close a loop. */
    private function wouldLoop(string $from, string $to): bool
    {
        $seen = [$from => true];
        $current = $to;
        for ($hop = 0; $hop < 20; $hop++) {
            if (isset($seen[$current])) {
                return true;
            }
            $seen[$current] = true;
            $next = $this->db->value('SELECT to_path FROM seo_redirects WHERE from_path = ?', [$current]);
            if ($next === null) {
                return false;
            }
            $current = (string)$next;
            if (preg_match('#^https?://#i', $current)) {
                return false;
            }
        }

        return true;
    }
}
