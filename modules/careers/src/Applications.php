<?php

declare(strict_types=1);

namespace Platform\Careers;

use Platform\Core\Auth\Auth;
use Platform\Core\Database\Connection;
use Platform\Core\Support\Clock;

/**
 * Applications against the organisation's own vacancies.
 *
 * An application is never deleted. A candidate who was rejected and reapplies deserves the
 * context, and an organisation that cannot show how it treated applicants cannot answer a
 * complaint about it. Withdrawal is a timestamp; rejection is a stage.
 *
 * A stage change always carries a note, because a stage with no reason is a record that
 * tells the next reviewer nothing and the candidate less.
 */
final class Applications
{
    public const STAGES = ['received', 'screening', 'shortlisted', 'interviewing', 'offered', 'hired', 'rejected'];
    public const CLOSED_STAGES = ['hired', 'rejected'];

    public function __construct(
        private readonly Connection $db,
        private readonly Vacancies $vacancies,
        private readonly Clock $clock = new Clock(),
    ) {
    }

    /**
     * Apply to a vacancy.
     *
     * @param array<string,mixed> $data
     * @return array{0:int|null,1:array<string,string>}
     */
    public function apply(int $vacancyId, array $data): array
    {
        $errors = [];
        $name = trim((string)($data['name'] ?? ''));
        $email = Auth::normaliseEmail((string)($data['email'] ?? ''));

        if (!$this->vacancies->openForApplication($vacancyId)) {
            // Checked here even though the form should not have been shown: a stale tab or
            // a direct POST must not get an application into a closed vacancy.
            $errors['vacancy_id'] = 'This vacancy is no longer open for applications.';
        }
        if ($name === '') {
            $errors['name'] = 'Your name is required.';
        }
        if (!Auth::isEmail($email)) {
            $errors['email'] = 'A valid e-mail address is required.';
        }
        if ($errors === [] && $this->findFor($vacancyId, $email) !== null) {
            // A double submission is a mistake, not two candidates; two rows means two
            // reviewers reading the same person independently.
            $errors['email'] = 'You have already applied for this vacancy.';
        }
        if ($errors !== []) {
            return [null, $errors];
        }

        $id = $this->db->insert('cr_applications', [
            'vacancy_id' => $vacancyId,
            'user_id'    => isset($data['user_id']) ? (int)$data['user_id'] : null,
            'resume_id'  => isset($data['resume_id']) ? (int)$data['resume_id'] : null,
            'name'       => mb_substr($name, 0, 191),
            'email'      => $email,
            'phone'      => mb_substr(trim((string)($data['phone'] ?? '')), 0, 48),
            'note'       => trim((string)($data['note'] ?? '')),
            'stage'      => 'received',
            'created_at' => $this->clock->now(),
            'updated_at' => $this->clock->now(),
        ]);

        return [$id, []];
    }

    /**
     * Move an application to another stage.
     *
     * @return array<string,string> errors; empty on success
     */
    public function moveTo(int $id, string $stage, string $note = ''): array
    {
        if (!in_array($stage, self::STAGES, true)) {
            return ['stage' => 'That is not an application stage.'];
        }
        $application = $this->find($id);
        if ($application === null) {
            return ['id' => 'No such application.'];
        }
        if ($application['withdrawn_at'] !== null) {
            // The candidate has taken themselves out; moving them along would produce
            // interview invitations for somebody who asked not to be contacted.
            return ['stage' => 'This application has been withdrawn.'];
        }
        if ($stage === 'rejected' && trim($note) === '') {
            // A rejection with no reason tells the next reviewer nothing and the candidate
            // less, and it is the record somebody will ask about.
            return ['stage_note' => 'Give a reason for the rejection.'];
        }

        $this->db->update('cr_applications', [
            'stage'      => $stage,
            'stage_note' => mb_substr(trim($note), 0, 500),
            'updated_at' => $this->clock->now(),
        ], ['id' => $id]);

        return [];
    }

    /**
     * The candidate withdraws.
     *
     * Kept as a record rather than deleted: an organisation that cannot show how it treated
     * applicants cannot answer a complaint about it.
     */
    public function withdraw(int $id): void
    {
        $this->db->update('cr_applications', [
            'withdrawn_at' => $this->clock->now(),
            'updated_at'   => $this->clock->now(),
        ], ['id' => $id]);
    }

    /** @return array<string,mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->first('SELECT * FROM cr_applications WHERE id = ?', [$id]);
    }

    /** @return array<string,mixed>|null */
    public function findFor(int $vacancyId, string $email): ?array
    {
        return $this->db->first(
            'SELECT * FROM cr_applications WHERE vacancy_id = ? AND email = ?',
            [$vacancyId, Auth::normaliseEmail($email)]
        );
    }

    /**
     * Applications for a vacancy, active ones first.
     *
     * Withdrawn applications sort last rather than being hidden: a reviewer should be able
     * to see that somebody withdrew, not wonder where they went.
     *
     * @return list<array<string,mixed>>
     */
    public function forVacancy(int $vacancyId, string $stage = ''): array
    {
        if (in_array($stage, self::STAGES, true)) {
            return $this->db->all(
                'SELECT * FROM cr_applications WHERE vacancy_id = ? AND stage = ?
                 ORDER BY withdrawn_at IS NOT NULL, created_at',
                [$vacancyId, $stage]
            );
        }

        return $this->db->all(
            'SELECT * FROM cr_applications WHERE vacancy_id = ?
             ORDER BY withdrawn_at IS NOT NULL, created_at',
            [$vacancyId]
        );
    }

    /** @return list<array<string,mixed>> */
    public function forCandidate(string $email): array
    {
        return $this->db->all(
            'SELECT a.*, v.title, v.reference, v.status AS vacancy_status
             FROM cr_applications a
             JOIN cr_vacancies v ON v.id = a.vacancy_id
             WHERE a.email = ? ORDER BY a.id DESC',
            [Auth::normaliseEmail($email)]
        );
    }

    /**
     * Counts by stage for a vacancy, every stage present.
     *
     * A stage missing from a summary reads as "not measured"; a zero reads as "nobody
     * there", and those are different answers.
     *
     * @return array<string,int>
     */
    public function summary(int $vacancyId): array
    {
        $summary = array_fill_keys(self::STAGES, 0);
        foreach ($this->db->all(
            'SELECT stage, COUNT(*) AS n FROM cr_applications
             WHERE vacancy_id = ? AND withdrawn_at IS NULL GROUP BY stage',
            [$vacancyId]
        ) as $row) {
            $stage = (string)$row['stage'];
            if (isset($summary[$stage])) {
                $summary[$stage] = (int)$row['n'];
            }
        }

        return $summary;
    }

    /**
     * Applications sitting in an early stage with nobody acting on them.
     *
     * The query that prevents the real failure here: a candidate left without an answer.
     *
     * @return list<array<string,mixed>>
     */
    public function awaitingResponse(int $days = 14): array
    {
        return $this->db->all(
            "SELECT a.*, v.title FROM cr_applications a
             JOIN cr_vacancies v ON v.id = a.vacancy_id
             WHERE a.withdrawn_at IS NULL
               AND a.stage IN ('received', 'screening')
               AND a.updated_at < ?
             ORDER BY a.updated_at",
            [$this->clock->now(-$days * 86400)]
        );
    }
}
