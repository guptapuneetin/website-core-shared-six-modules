<?php

declare(strict_types=1);

namespace Platform\ResumeBuilder;

use Platform\Core\Database\Connection;
use Platform\Core\Support\Clock;

/**
 * Saving and loading resumes against a user account.
 *
 * Against an account on purpose. A resume kept only in the browser is lost when the browser
 * is cleared, and a candidate who comes back to update their CV and finds it gone does not
 * come back again.
 *
 * The limits here are the ones that matter on shared hosting: a per-resume byte cap, and a
 * cap on how many one account may keep. Without them, one account can fill the database and
 * take the site down for everybody.
 */
final class Store
{
    /*
     * 128 KiB. Chosen so the limit can actually be reached: Resume's per-section caps top
     * out at roughly 161 KiB of JSON, so a larger figure here would be a check that can
     * never fire — which is worse than no check, because it reads as protection. A typical
     * resume is under 10 KiB, so this is still far more than anybody needs.
     */
    public const MAX_BYTES = 131072;
    public const MAX_PER_ACCOUNT = 10;

    public function __construct(
        private readonly Connection $db,
        private readonly Scorer $scorer = new Scorer(),
        private readonly Clock $clock = new Clock(),
    ) {
    }

    /**
     * Save a resume, creating or replacing one the account already owns.
     *
     * $id is checked against $userId rather than trusted: an id arrives from the browser, and
     * without the check a candidate could overwrite somebody else's resume by changing a
     * number in a form.
     *
     * @return array{0:int|null,1:array<string,string>}
     */
    public function save(int $userId, Resume $resume, ?int $id = null, string $title = ''): array
    {
        $json = $resume->toJson();
        $bytes = strlen($json);
        if ($bytes > self::MAX_BYTES) {
            return [null, ['data' => 'This resume is too large to save. Shorten the longer sections.']];
        }

        $scored = $this->scorer->score($resume);
        $title = trim($title) !== '' ? mb_substr(trim($title), 0, 191) : $resume->suggestedTitle();

        if ($id !== null) {
            $existing = $this->db->first('SELECT id FROM rb_resumes WHERE id = ? AND user_id = ?', [$id, $userId]);
            if ($existing === null) {
                return [null, ['id' => 'That resume was not found in your account.']];
            }
            $this->db->update('rb_resumes', [
                'title'      => $title,
                'data'       => $json,
                'bytes'      => $bytes,
                'score'      => $scored['score'],
                'updated_at' => $this->clock->now(),
            ], ['id' => $id]);

            return [$id, []];
        }

        if ($this->count($userId) >= self::MAX_PER_ACCOUNT) {
            return [null, ['id' => sprintf(
                'You can keep up to %d resumes. Delete one to save another.',
                self::MAX_PER_ACCOUNT
            )]];
        }

        $newId = $this->db->insert('rb_resumes', [
            'user_id'    => $userId,
            'title'      => $title,
            'data'       => $json,
            'bytes'      => $bytes,
            'score'      => $scored['score'],
            'created_at' => $this->clock->now(),
            'updated_at' => $this->clock->now(),
        ]);

        return [$newId, []];
    }

    /** Load a resume the account owns, or null. */
    public function load(int $userId, int $id): ?Resume
    {
        $row = $this->db->first('SELECT data FROM rb_resumes WHERE id = ? AND user_id = ?', [$id, $userId]);

        return $row === null ? null : Resume::fromJson((string)$row['data']);
    }

    /**
     * The account's resumes, without their contents.
     *
     * Without the JSON on purpose: a list page needs titles and dates, and loading ten full
     * resumes to render a list of ten links is work nobody asked for.
     *
     * @return list<array<string,mixed>>
     */
    public function listFor(int $userId): array
    {
        return $this->db->all(
            'SELECT id, title, bytes, score, created_at, updated_at
             FROM rb_resumes WHERE user_id = ? ORDER BY updated_at DESC',
            [$userId]
        );
    }

    public function count(int $userId): int
    {
        return (int)$this->db->value('SELECT COUNT(*) FROM rb_resumes WHERE user_id = ?', [$userId]);
    }

    /** Delete a resume the account owns. Returns whether anything was deleted. */
    public function delete(int $userId, int $id): bool
    {
        return $this->db->delete('rb_resumes', ['id' => $id, 'user_id' => $userId]) > 0;
    }

    /**
     * Training suggested for the gaps in a resume.
     *
     * Matched on skills the resume does not already list, so somebody is not told to learn
     * what they have just said they know.
     *
     * @return list<array<string,mixed>>
     */
    public function suggestedTraining(Resume $resume, int $limit = 5): array
    {
        $have = array_map(
            static fn(string $s): string => strtolower(trim($s)),
            $resume->section('skills')
        );

        $rows = $this->db->all('SELECT * FROM rb_suggested_training WHERE active = 1 ORDER BY id');
        $out = [];
        foreach ($rows as $row) {
            if (in_array(strtolower((string)$row['skill_key']), $have, true)) {
                continue;
            }
            $out[] = $row;
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }
}
