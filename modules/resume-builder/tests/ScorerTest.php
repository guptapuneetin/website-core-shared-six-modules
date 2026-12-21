<?php

declare(strict_types=1);

namespace Platform\ResumeBuilder\Tests;

use Platform\ResumeBuilder\Resume;

final class ScorerTest extends TestCase
{
    public function testACompleteResumeScoresFullMarksWithNothingOutstanding(): void
    {
        $result = $this->scorer->score($this->completeResume());
        self::assertSame(100, $result['score']);
        self::assertSame(100, $result['max']);
        self::assertSame([], $result['suggestions']);
    }

    public function testAnEmptyResumeScoresZeroAndSaysWhatToDo(): void
    {
        $result = $this->scorer->score(Resume::fromArray([]));
        self::assertSame(0, $result['score']);
        // The whole point: a number with no attached action makes somebody feel worse
        // without helping.
        self::assertGreaterThanOrEqual(6, count($result['suggestions']));
        foreach ($result['suggestions'] as $suggestion) {
            self::assertNotSame('', $suggestion['fix']);
            self::assertGreaterThan(0, $suggestion['marks']);
        }
    }

    public function testEveryLostMarkIsAccountedForByASuggestion(): void
    {
        $data = $this->completeResume()->data;
        unset($data['contact']['phone']);
        $data['skills'] = ['ELISA'];
        $result = $this->scorer->score(Resume::fromArray($data));

        // Clearing every suggestion must close the gap exactly, or the score is unreachable
        // and the list is a lie.
        $outstanding = array_sum(array_column($result['suggestions'], 'marks'));
        self::assertSame($result['max'] - $result['score'], $outstanding);
    }

    public function testSuggestionsAreOrderedByTheMarksTheyRecover(): void
    {
        $result = $this->scorer->score(Resume::fromArray(['contact' => ['name' => 'Priya']]));
        $marks = array_column($result['suggestions'], 'marks');
        // Somebody working through the list should spend their time where it counts.
        self::assertSame($marks, array_reverse(array_reverse($marks)));
        for ($i = 1; $i < count($marks); $i++) {
            self::assertGreaterThanOrEqual($marks[$i], $marks[$i - 1]);
        }
    }

    public function testMissingContactDetailsAreNamedSpecifically(): void
    {
        $data = $this->completeResume()->data;
        unset($data['contact']['email'], $data['contact']['phone']);
        $result = $this->scorer->score(Resume::fromArray($data));

        $fix = $this->fixFor($result, 'contact');
        self::assertStringContainsString('e-mail address', $fix);
        self::assertStringContainsString('phone number', $fix);
    }

    public function testBulletsNotStartingWithAnActionVerbAreFlagged(): void
    {
        $data = $this->completeResume()->data;
        $data['experience'][0]['bullets'] = [
            'Responsible for running 3 assays a week.',
            'Worked on the validation of 2 methods.',
        ];
        $result = $this->scorer->score(Resume::fromArray($data));

        $fix = $this->fixFor($result, 'bullets');
        self::assertStringContainsString('action verb', $fix);
        self::assertStringContainsString('2 bullets do', $fix, 'plural agreement');
    }

    public function testSingularAgreementForASingleWeakBullet(): void
    {
        $data = $this->completeResume()->data;
        $data['experience'][0]['bullets'] = ['Responsible for 3 assays a week.'];
        $result = $this->scorer->score(Resume::fromArray($data));
        // "1 bullets do not" is the kind of detail that makes a tool feel unfinished.
        self::assertStringContainsString('1 bullet does', $this->fixFor($result, 'bullets'));
    }

    public function testQuantificationAsksForAThirdNotEveryLine(): void
    {
        $data = $this->completeResume()->data;
        $data['experience'][0]['bullets'] = [
            'Developed sandwich ELISA assays from screening to validation.',
            'Reduced assay turnaround by reworking the wash protocol.',
            'Trained junior analysts on plate handling.',
        ];
        $result = $this->scorer->score(Resume::fromArray($data));

        $fix = $this->fixFor($result, 'quantified');
        // Insisting every line carries a number produces invented ones, which is worse than
        // a plain description — and the suggestion says so.
        self::assertStringContainsString('at least 1', $fix);
        self::assertStringContainsString('invented figure is worse', $fix);
    }

    public function testOneNumberInThreeBulletsIsEnough(): void
    {
        $data = $this->completeResume()->data;
        $data['experience'][0]['bullets'] = [
            'Developed 3 sandwich ELISA assays from screening to validation.',
            'Reduced assay turnaround by reworking the wash protocol.',
            'Trained junior analysts on plate handling.',
        ];
        $result = $this->scorer->score(Resume::fromArray($data));
        self::assertSame('', $this->fixFor($result, 'quantified'));
    }

    public function testARoleMissingItsStartDateIsFlagged(): void
    {
        $data = $this->completeResume()->data;
        $data['experience'][0]['started_on'] = '';
        $result = $this->scorer->score(Resume::fromArray($data));
        self::assertStringContainsString('start date', $this->fixFor($result, 'experience'));
    }

    public function testARoleWithNoBulletsIsNamedInTheSuggestion(): void
    {
        $data = $this->completeResume()->data;
        $data['experience'][] = ['title' => 'Lab Assistant', 'employer' => 'Beta Labs', 'started_on' => '2021-06'];
        $result = $this->scorer->score(Resume::fromArray($data));

        // A role with nothing under it tells a reader nothing — and naming which role it is
        // saves the candidate hunting for it.
        $fix = $this->fixFor($result, 'described');
        self::assertStringContainsString('Lab Assistant', $fix);
    }

    public function testConcisionIsNotPenalised(): void
    {
        // The check this replaced counted words, which marked a tight, complete resume down
        // for being exactly as long as it should be.
        $result = $this->scorer->score($this->completeResume());
        self::assertSame(100, $result['score'], 'a complete one-role resume is not "too short"');
    }

    public function testTheScoreNeverExceedsTheMaximum(): void
    {
        // A guard against a weight change making the total unreachable or over 100.
        $result = $this->scorer->score($this->completeResume());
        self::assertLessThanOrEqual($result['max'], $result['score']);
        self::assertSame(100, $result['max'], 'the declared weights must total 100');
    }

    /** @param array{suggestions:list<array{section:string,marks:int,fix:string}>} $result */
    private function fixFor(array $result, string $section): string
    {
        foreach ($result['suggestions'] as $suggestion) {
            if ($suggestion['section'] === $section) {
                return $suggestion['fix'];
            }
        }

        return '';
    }
}
