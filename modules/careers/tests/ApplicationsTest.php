<?php

declare(strict_types=1);

namespace Platform\Careers\Tests;

final class ApplicationsTest extends TestCase
{
    /** @return array<string,mixed> */
    private function candidate(): array
    {
        return ['name' => 'Priya Nair', 'email' => 'priya@example.com', 'phone' => '+91 98100 00000'];
    }

    public function testApplyToAnOpenVacancy(): void
    {
        $vacancyId = $this->publishedVacancy();
        [$id, $errors] = $this->applications->apply($vacancyId, $this->candidate());

        self::assertSame([], $errors);
        self::assertSame('received', $this->applications->find((int)$id)['stage']);
    }

    public function testApplyingToADraftVacancyIsRefused(): void
    {
        [$draftId] = $this->vacancies->create(['title' => 'Role', 'description' => 'Work.']);
        [$id, $errors] = $this->applications->apply((int)$draftId, $this->candidate());

        // A stale tab or a direct POST must not get an application into an unpublished job.
        self::assertNull($id);
        self::assertArrayHasKey('vacancy_id', $errors);
    }

    public function testApplyingToAClosedVacancyIsRefused(): void
    {
        $vacancyId = $this->publishedVacancy();
        $this->vacancies->close($vacancyId);

        [$id, $errors] = $this->applications->apply($vacancyId, $this->candidate());
        self::assertNull($id);
        self::assertArrayHasKey('vacancy_id', $errors);
    }

    public function testApplyingTwiceIsRefused(): void
    {
        $vacancyId = $this->publishedVacancy();
        $this->applications->apply($vacancyId, $this->candidate());
        [$id, $errors] = $this->applications->apply($vacancyId, $this->candidate());

        // A double submission is a mistake, not two candidates; two rows means two reviewers
        // reading the same person independently.
        self::assertNull($id);
        self::assertArrayHasKey('email', $errors);
        self::assertCount(1, $this->applications->forVacancy($vacancyId));
    }

    public function testTheSameCandidateMayApplyToDifferentVacancies(): void
    {
        $first = $this->publishedVacancy('Research Associate');
        $second = $this->publishedVacancy('Lab Analyst');

        self::assertSame([], $this->applications->apply($first, $this->candidate())[1]);
        self::assertSame([], $this->applications->apply($second, $this->candidate())[1]);
        self::assertCount(2, $this->applications->forCandidate('priya@example.com'));
    }

    public function testEmailIsNormalisedSoACaseChangeIsNotANewApplication(): void
    {
        $vacancyId = $this->publishedVacancy();
        $this->applications->apply($vacancyId, $this->candidate());
        [$id, $errors] = $this->applications->apply(
            $vacancyId,
            ['name' => 'Priya Nair', 'email' => 'PRIYA@Example.com']
        );
        self::assertNull($id);
        self::assertArrayHasKey('email', $errors);
    }

    public function testRejectionRequiresAReason(): void
    {
        $vacancyId = $this->publishedVacancy();
        [$id] = $this->applications->apply($vacancyId, $this->candidate());

        // A rejection with no reason tells the next reviewer nothing and the candidate less,
        // and it is the record somebody will ask about.
        self::assertArrayHasKey('stage_note', $this->applications->moveTo((int)$id, 'rejected'));
        self::assertSame([], $this->applications->moveTo((int)$id, 'rejected', 'Looking for more assay-development experience'));
        self::assertSame('rejected', $this->applications->find((int)$id)['stage']);
    }

    public function testAnUnknownStageIsRefused(): void
    {
        $vacancyId = $this->publishedVacancy();
        [$id] = $this->applications->apply($vacancyId, $this->candidate());
        self::assertArrayHasKey('stage', $this->applications->moveTo((int)$id, 'maybe-later'));
    }

    public function testAWithdrawnApplicationCannotBeMovedAlong(): void
    {
        $vacancyId = $this->publishedVacancy();
        [$id] = $this->applications->apply($vacancyId, $this->candidate());
        $this->applications->withdraw((int)$id);

        // Otherwise an interview invitation goes to somebody who asked not to be contacted.
        self::assertArrayHasKey('stage', $this->applications->moveTo((int)$id, 'shortlisted'));
        // The record stays: an organisation that cannot show how it treated applicants
        // cannot answer a complaint about it.
        self::assertNotNull($this->applications->find((int)$id));
    }

    public function testWithdrawnApplicationsSortLastRatherThanDisappearing(): void
    {
        $vacancyId = $this->publishedVacancy();
        [$withdrawn] = $this->applications->apply($vacancyId, $this->candidate());
        [$active] = $this->applications->apply($vacancyId, ['name' => 'Ravi Shah', 'email' => 'ravi@example.com']);
        $this->applications->withdraw((int)$withdrawn);

        // A reviewer should see that somebody withdrew, not wonder where they went.
        $list = $this->applications->forVacancy($vacancyId);
        self::assertCount(2, $list);
        self::assertSame((int)$active, (int)$list[0]['id']);
    }

    public function testSummaryReportsEveryStageIncludingZeros(): void
    {
        $vacancyId = $this->publishedVacancy();
        [$a] = $this->applications->apply($vacancyId, $this->candidate());
        [$b] = $this->applications->apply($vacancyId, ['name' => 'Ravi Shah', 'email' => 'ravi@example.com']);
        $this->applications->moveTo((int)$b, 'shortlisted', 'Strong assay background');

        $summary = $this->applications->summary($vacancyId);
        // A stage missing from a summary reads as "not measured"; a zero reads as "nobody
        // there", and those are different answers.
        self::assertCount(7, $summary);
        self::assertSame(1, $summary['received']);
        self::assertSame(1, $summary['shortlisted']);
        self::assertSame(0, $summary['hired']);
    }

    public function testWithdrawnApplicationsAreNotCountedInTheSummary(): void
    {
        $vacancyId = $this->publishedVacancy();
        [$id] = $this->applications->apply($vacancyId, $this->candidate());
        $this->applications->withdraw((int)$id);
        self::assertSame(0, $this->applications->summary($vacancyId)['received']);
    }

    public function testAwaitingResponseFindsCandidatesLeftWithoutAnAnswer(): void
    {
        $vacancyId = $this->publishedVacancy();
        [$stale] = $this->applications->apply($vacancyId, $this->candidate());
        [$fresh] = $this->applications->apply($vacancyId, ['name' => 'Ravi Shah', 'email' => 'ravi@example.com']);
        $this->db->update('cr_applications', ['updated_at' => $this->clock->now(-86400 * 30)], ['id' => (int)$stale]);

        $waiting = $this->applications->awaitingResponse(14);
        self::assertCount(1, $waiting);
        self::assertSame((int)$stale, (int)$waiting[0]['id']);
    }

    public function testAwaitingResponseIgnoresApplicationsAlreadyProgressed(): void
    {
        $vacancyId = $this->publishedVacancy();
        [$id] = $this->applications->apply($vacancyId, $this->candidate());
        $this->applications->moveTo((int)$id, 'interviewing', 'Booked for Thursday');
        $this->db->update('cr_applications', ['updated_at' => $this->clock->now(-86400 * 30)], ['id' => (int)$id]);

        // Somebody mid-interview is not waiting for a first answer.
        self::assertCount(0, $this->applications->awaitingResponse(14));
    }

    public function testDeletingAVacancyCascadesToItsApplications(): void
    {
        $vacancyId = $this->publishedVacancy();
        $this->applications->apply($vacancyId, $this->candidate());
        $this->db->delete('cr_vacancies', ['id' => $vacancyId]);
        self::assertSame(0, (int)$this->db->value('SELECT COUNT(*) FROM cr_applications'));
    }

    public function testAnInvalidEmailIsRefused(): void
    {
        $vacancyId = $this->publishedVacancy();
        [$id, $errors] = $this->applications->apply($vacancyId, ['name' => 'Priya', 'email' => 'not-an-address']);
        self::assertNull($id);
        self::assertArrayHasKey('email', $errors);
    }
}
