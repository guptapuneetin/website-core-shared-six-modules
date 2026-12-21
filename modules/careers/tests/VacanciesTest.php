<?php

declare(strict_types=1);

namespace Platform\Careers\Tests;

final class VacanciesTest extends TestCase
{
    public function testAVacancyStartsAsADraftAndIsNotPubliclyReachable(): void
    {
        [$id] = $this->vacancies->create(['title' => 'Research Associate', 'description' => 'Work.']);
        $slug = (string)$this->vacancies->find((int)$id)['slug'];

        // A half-written vacancy must not appear because somebody saved it to finish later.
        self::assertSame('draft', $this->vacancies->find((int)$id)['status']);
        self::assertNull($this->vacancies->published($slug));
        self::assertCount(0, $this->vacancies->openList());
    }

    public function testPublishingRequiresADescription(): void
    {
        [$id] = $this->vacancies->create(['title' => 'Research Associate']);
        $errors = $this->vacancies->publish((int)$id);

        // A published vacancy with no description makes the organisation look careless at
        // the first point of contact.
        self::assertArrayHasKey('description', $errors);
        self::assertSame('draft', $this->vacancies->find((int)$id)['status']);
    }

    public function testAVacancyCannotBePublishedWithAClosingDateInThePast(): void
    {
        [$id] = $this->vacancies->create([
            'title' => 'Research Associate', 'description' => 'Work.', 'closes_on' => '2020-01-01',
        ]);
        self::assertArrayHasKey('closes_on', $this->vacancies->publish((int)$id));
    }

    public function testAMalformedClosingDateIsRefusedRatherThanGuessed(): void
    {
        [$id, $errors] = $this->vacancies->create([
            'title' => 'Research Associate', 'closes_on' => 'end of March',
        ]);
        self::assertNull($id);
        self::assertArrayHasKey('closes_on', $errors);
    }

    public function testCloseExpiredClosesVacanciesPastTheirDate(): void
    {
        $expired = $this->publishedVacancy('Expired role', ['closes_on' => $this->dateIn(2)]);
        $current = $this->publishedVacancy('Current role', ['closes_on' => $this->dateIn(30)]);
        // Push one past its date the way the passage of time would.
        $this->db->update('cr_vacancies', ['closes_on' => '2020-01-01'], ['id' => $expired]);

        self::assertSame(1, $this->vacancies->closeExpired());
        self::assertSame('closed', $this->vacancies->find($expired)['status']);
        self::assertSame('published', $this->vacancies->find($current)['status']);
    }

    public function testApplicationsAreRefusedPastTheClosingDateEvenBeforeTheTaskRuns(): void
    {
        $id = $this->publishedVacancy('Role', ['closes_on' => $this->dateIn(5)]);
        $this->db->update('cr_vacancies', ['closes_on' => '2020-01-01'], ['id' => $id]);

        // The scheduled task may not have run yet; a candidate must not be able to apply in
        // that window.
        self::assertFalse($this->vacancies->openForApplication($id));
        self::assertSame('published', $this->vacancies->find($id)['status'], 'still published, but not open');
    }

    public function testAVacancyWithNoClosingDateStaysOpen(): void
    {
        $id = $this->publishedVacancy();
        self::assertTrue($this->vacancies->openForApplication($id));
        self::assertSame(0, $this->vacancies->closeExpired());
    }

    public function testOpenListPutsTheSoonestClosingFirstAndUndatedLast(): void
    {
        $this->publishedVacancy('Open ended');
        $this->publishedVacancy('Closes later', ['closes_on' => $this->dateIn(60)]);
        $this->publishedVacancy('Closes soon', ['closes_on' => $this->dateIn(3)]);

        // No date means "open until filled", which is not more urgent than one closing on
        // Friday.
        self::assertSame(
            ['Closes soon', 'Closes later', 'Open ended'],
            array_column($this->vacancies->openList(), 'title')
        );
    }

    public function testClosingAVacancyTakesItOffThePublicList(): void
    {
        $id = $this->publishedVacancy();
        $slug = (string)$this->vacancies->find($id)['slug'];
        $this->vacancies->close($id);

        self::assertNull($this->vacancies->published($slug));
        self::assertFalse($this->vacancies->openForApplication($id));
        // The record stays, with its applications.
        self::assertNotNull($this->vacancies->find($id));
    }

    public function testRepublishingKeepsTheOriginalPublicationDate(): void
    {
        $id = $this->publishedVacancy();
        $first = (string)$this->vacancies->find($id)['published_at'];
        $this->vacancies->close($id);
        $this->vacancies->publish($id);

        // "Posted on" should not jump forward because somebody closed and reopened it.
        self::assertSame($first, (string)$this->vacancies->find($id)['published_at']);
        self::assertNull($this->vacancies->find($id)['closed_at']);
    }

    public function testSlugsAndReferencesAreUnique(): void
    {
        [$first] = $this->vacancies->create(['title' => 'Research Associate']);
        [$second] = $this->vacancies->create(['title' => 'Research Associate']);

        self::assertSame('research-associate', $this->vacancies->find((int)$first)['slug']);
        self::assertSame('research-associate-2', $this->vacancies->find((int)$second)['slug']);
        self::assertMatchesRegularExpression('/^VAC-\d{4}-001$/', (string)$this->vacancies->find((int)$first)['reference']);
        self::assertMatchesRegularExpression('/^VAC-\d{4}-002$/', (string)$this->vacancies->find((int)$second)['reference']);
    }

    public function testAnUnknownEmploymentTypeIsRefusedOnUpdate(): void
    {
        [$id] = $this->vacancies->create(['title' => 'Role']);
        self::assertArrayHasKey('employment_type', $this->vacancies->update((int)$id, ['employment_type' => 'gig']));
    }
}
