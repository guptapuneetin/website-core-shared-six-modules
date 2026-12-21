<?php

declare(strict_types=1);

namespace Platform\Careers;

use Platform\Core\Database\Connection;
use Platform\Core\Support\Clock;
use Platform\Core\Support\Str;

/**
 * The organisation's own vacancies.
 *
 * Draft, published, closed. A vacancy is not visible until it is published deliberately, and
 * a closing date closes it without anybody remembering to: the commonest failure of a
 * careers page is a job that closed months ago still collecting applications, which wastes
 * the candidate's effort and the reviewer's time.
 *
 * `openForApplication()` is the single gate every application passes through, so the rule
 * lives in one place rather than in each form that posts to it.
 */
final class Vacancies
{
    public const STATUSES = ['draft', 'published', 'closed'];
    public const TYPES = ['permanent', 'contract', 'internship', 'part-time', 'temporary'];

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock = new Clock(),
    ) {
    }

    /**
     * @param array<string,mixed> $data
     * @return array{0:int|null,1:array<string,string>}
     */
    public function create(array $data): array
    {
        $errors = [];
        $title = trim((string)($data['title'] ?? ''));
        $closesOn = substr(trim((string)($data['closes_on'] ?? '')), 0, 10);

        if ($title === '') {
            $errors['title'] = 'A job title is required.';
        }
        if ($closesOn !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $closesOn)) {
            $errors['closes_on'] = 'Give the closing date as YYYY-MM-DD, or leave it blank.';
        }
        if ($errors !== []) {
            return [null, $errors];
        }

        $id = $this->db->insert('cr_vacancies', [
            'reference'        => $this->nextReference(),
            'slug'            => $this->uniqueSlug($title),
            'title'           => mb_substr($title, 0, 191),
            'department'      => trim((string)($data['department'] ?? '')),
            'location'        => trim((string)($data['location'] ?? '')),
            'employment_type' => in_array($data['employment_type'] ?? '', self::TYPES, true)
                ? (string)$data['employment_type'] : 'permanent',
            'summary'         => mb_substr(trim((string)($data['summary'] ?? '')), 0, 500),
            'description'     => trim((string)($data['description'] ?? '')),
            'requirements'    => trim((string)($data['requirements'] ?? '')),
            'experience_years' => max(0, (int)($data['experience_years'] ?? 0)),
            // Draft by default: a half-written vacancy must not appear because somebody
            // saved it to finish later.
            'status'          => 'draft',
            'closes_on'       => $closesOn !== '' ? $closesOn : null,
            'created_at'      => $this->clock->now(),
            'updated_at'      => $this->clock->now(),
        ]);

        return [$id, []];
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,string> errors; empty on success
     */
    public function update(int $id, array $data): array
    {
        if ($this->find($id) === null) {
            return ['id' => 'No such vacancy.'];
        }
        $set = ['updated_at' => $this->clock->now()];
        foreach (['title', 'department', 'location', 'summary', 'description', 'requirements'] as $field) {
            if (array_key_exists($field, $data)) {
                $set[$field] = trim((string)$data[$field]);
            }
        }
        if (array_key_exists('experience_years', $data)) {
            $set['experience_years'] = max(0, (int)$data['experience_years']);
        }
        if (array_key_exists('employment_type', $data)) {
            if (!in_array($data['employment_type'], self::TYPES, true)) {
                return ['employment_type' => 'That is not an employment type.'];
            }
            $set['employment_type'] = (string)$data['employment_type'];
        }
        if (array_key_exists('closes_on', $data)) {
            $closesOn = substr(trim((string)$data['closes_on']), 0, 10);
            if ($closesOn !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $closesOn)) {
                return ['closes_on' => 'Give the closing date as YYYY-MM-DD, or leave it blank.'];
            }
            $set['closes_on'] = $closesOn !== '' ? $closesOn : null;
        }
        $this->db->update('cr_vacancies', $set, ['id' => $id]);

        return [];
    }

    /** @return array<string,string> errors; empty on success */
    public function publish(int $id): array
    {
        $vacancy = $this->find($id);
        if ($vacancy === null) {
            return ['id' => 'No such vacancy.'];
        }
        if (trim((string)$vacancy['description']) === '') {
            // A published vacancy with no description tells a candidate nothing and makes
            // the organisation look careless at the first point of contact.
            return ['description' => 'Add a description before publishing.'];
        }
        if ($vacancy['closes_on'] !== null && (string)$vacancy['closes_on'] < $this->clock->today()) {
            return ['closes_on' => 'The closing date has already passed.'];
        }

        $this->db->update('cr_vacancies', [
            'status'       => 'published',
            'published_at' => $vacancy['published_at'] ?? $this->clock->now(),
            'closed_at'    => null,
            'updated_at'   => $this->clock->now(),
        ], ['id' => $id]);

        return [];
    }

    public function close(int $id): void
    {
        $this->db->update('cr_vacancies', [
            'status'     => 'closed',
            'closed_at'  => $this->clock->now(),
            'updated_at' => $this->clock->now(),
        ], ['id' => $id]);
    }

    /**
     * Close published vacancies whose closing date has passed.
     *
     * Run from a scheduled task. The commonest failure of a careers page is a job that
     * closed months ago still collecting applications.
     */
    public function closeExpired(): int
    {
        return $this->db->run(
            "UPDATE cr_vacancies SET status = 'closed', closed_at = ?, updated_at = ?
             WHERE status = 'published' AND closes_on IS NOT NULL AND closes_on < ?",
            [$this->clock->now(), $this->clock->now(), $this->clock->today()]
        )->rowCount();
    }

    /** @return array<string,mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->first('SELECT * FROM cr_vacancies WHERE id = ?', [$id]);
    }

    /** A published vacancy by slug, or null — drafts and closed jobs are not reachable. */
    public function published(string $slug): ?array
    {
        return $this->db->first(
            "SELECT * FROM cr_vacancies WHERE slug = ? AND status = 'published'",
            [trim($slug)]
        );
    }

    /**
     * Published vacancies, soonest closing first.
     *
     * A vacancy with no closing date sits at the end rather than the top: no date means
     * "open until filled", which is not more urgent than one closing on Friday.
     *
     * @return list<array<string,mixed>>
     */
    public function openList(int $limit = 100): array
    {
        return $this->db->all(
            "SELECT * FROM cr_vacancies WHERE status = 'published'
             ORDER BY COALESCE(closes_on, '9999-12-31'), title
             LIMIT " . max(1, min(500, $limit))
        );
    }

    /** @return list<array<string,mixed>> */
    public function all(string $status = ''): array
    {
        if (in_array($status, self::STATUSES, true)) {
            return $this->db->all('SELECT * FROM cr_vacancies WHERE status = ? ORDER BY id DESC', [$status]);
        }

        return $this->db->all('SELECT * FROM cr_vacancies ORDER BY id DESC');
    }

    /**
     * Whether a vacancy can be applied to right now.
     *
     * The single gate every application passes through, so the rule lives in one place
     * rather than in each form that posts to it. The date is checked here as well as by
     * `closeExpired()`, because the scheduled task may not have run yet and a candidate
     * should not be able to apply in that window.
     */
    public function openForApplication(int $id): bool
    {
        $vacancy = $this->find($id);
        if ($vacancy === null || (string)$vacancy['status'] !== 'published') {
            return false;
        }

        return $vacancy['closes_on'] === null || (string)$vacancy['closes_on'] >= $this->clock->today();
    }

    private function uniqueSlug(string $title): string
    {
        $base = Str::slug($title);
        $slug = $base;
        $n = 2;
        while ($this->db->value('SELECT 1 FROM cr_vacancies WHERE slug = ?', [$slug]) !== null) {
            $slug = $base . '-' . $n++;
        }

        return $slug;
    }

    private function nextReference(): string
    {
        $year = substr($this->clock->today(), 0, 4);
        $last = (string)$this->db->value(
            "SELECT reference FROM cr_vacancies WHERE reference LIKE ? ESCAPE '\\'
             ORDER BY reference DESC LIMIT 1",
            ["VAC-{$year}-%"]
        );
        $n = $last !== '' ? (int)substr($last, -3) + 1 : 1;

        return sprintf('VAC-%s-%03d', $year, $n);
    }
}
