<?php

declare(strict_types=1);

namespace Platform\ResumeBuilder;

/**
 * Scores a resume and says what to fix.
 *
 * Two principles behind the design:
 *
 * 1. **Every lost mark names a specific fix.** A score with no attached action is a number
 *    that makes somebody feel worse without helping. Each check returns the change to make,
 *    so "72%" is always accompanied by the list that closes the gap.
 * 2. **The checks are mechanical, never judgements about the person.** Whether a bullet
 *    opens with a verb or carries a number is checkable; whether somebody is a good
 *    candidate is not, and a tool that implies otherwise is doing harm with false authority.
 *
 * The weights are declared in one place so an install can tune them for its own field
 * without hunting through the logic.
 */
final class Scorer
{
    /** Points per check; they total 100. */
    private const WEIGHTS = [
        'contact'       => 15,
        'summary'       => 10,
        'experience'    => 20,
        'bullets'       => 20,
        'quantified'    => 10,
        'education'     => 10,
        'skills'        => 10,
        'described'     => 5,
    ];

    /** Verbs a bullet reads better for starting with. Indicative, not exhaustive. */
    private const ACTION_VERBS = [
        'achieved', 'analysed', 'analyzed', 'built', 'co-ordinated', 'coordinated', 'created',
        'cut', 'delivered', 'designed', 'developed', 'devised', 'diagnosed', 'documented',
        'established', 'evaluated', 'implemented', 'improved', 'increased', 'introduced',
        'led', 'maintained', 'managed', 'measured', 'optimised', 'optimized', 'performed',
        'prepared', 'presented', 'processed', 'produced', 'published', 'reduced', 'resolved',
        'reviewed', 'ran', 'set', 'standardised', 'standardized', 'supervised', 'tested',
        'trained', 'validated', 'wrote',
    ];

    /**
     * Score a resume.
     *
     * @return array{score:int,max:int,suggestions:list<array{section:string,marks:int,fix:string}>}
     */
    public function score(Resume $resume): array
    {
        $suggestions = [];
        $earned = 0;

        foreach ($this->checks($resume) as $section => [$awarded, $available, $fix]) {
            $earned += $awarded;
            if ($awarded < $available) {
                $suggestions[] = [
                    'section' => $section,
                    'marks'   => $available - $awarded,
                    'fix'     => $fix,
                ];
            }
        }

        // Largest gap first: somebody working through the list should spend their time
        // where it changes the score most.
        usort($suggestions, static fn(array $a, array $b): int => $b['marks'] <=> $a['marks']);

        return ['score' => $earned, 'max' => array_sum(self::WEIGHTS), 'suggestions' => $suggestions];
    }

    /**
     * Each check as [marks awarded, marks available, the fix if short].
     *
     * @return array<string,array{0:int,1:int,2:string}>
     */
    private function checks(Resume $resume): array
    {
        $contact = $resume->section('contact');
        $experience = $resume->section('experience');
        $education = $resume->section('education');
        $skills = $resume->section('skills');

        return [
            'contact'    => $this->contactCheck($contact),
            'summary'    => $this->summaryCheck((string)($resume->data['summary'] ?? '')),
            'experience' => $this->experienceCheck($experience),
            'bullets'    => $this->bulletCheck($experience),
            'quantified' => $this->quantifiedCheck($experience),
            'education'  => $this->educationCheck($education),
            'skills'     => $this->skillsCheck($skills),
            'described'  => $this->describedCheck($experience),
        ];
    }

    /** @param array<string,mixed> $contact @return array{0:int,1:int,2:string} */
    private function contactCheck(array $contact): array
    {
        $max = self::WEIGHTS['contact'];
        $missing = [];
        foreach (['name' => 'your name', 'email' => 'an e-mail address', 'phone' => 'a phone number'] as $field => $label) {
            if (trim((string)($contact[$field] ?? '')) === '') {
                $missing[] = $label;
            }
        }
        if ($missing === []) {
            return [$max, $max, ''];
        }

        // A resume that cannot be replied to fails at the first step, whatever else it says.
        return [
            (int)round($max * (3 - count($missing)) / 3),
            $max,
            'Add ' . self::join($missing) . ' — an employer who cannot reach you will move on.',
        ];
    }

    /** @return array{0:int,1:int,2:string} */
    private function summaryCheck(string $summary): array
    {
        $max = self::WEIGHTS['summary'];
        $words = str_word_count($summary);
        if ($words >= 25) {
            return [$max, $max, ''];
        }
        if ($words === 0) {
            return [0, $max, 'Add a short summary: two or three sentences on what you do and what you are looking for.'];
        }

        return [(int)round($max / 2), $max, 'Expand the summary to two or three full sentences — it is the first thing read.'];
    }

    /** @param list<array<string,mixed>> $experience @return array{0:int,1:int,2:string} */
    private function experienceCheck(array $experience): array
    {
        $max = self::WEIGHTS['experience'];
        if ($experience === []) {
            return [0, $max, 'Add your work experience, including internships, placements and project work.'];
        }

        $incomplete = 0;
        foreach ($experience as $role) {
            if (trim((string)($role['title'] ?? '')) === ''
                || trim((string)($role['employer'] ?? '')) === ''
                || (string)($role['started_on'] ?? '') === '') {
                $incomplete++;
            }
        }
        if ($incomplete === 0) {
            return [$max, $max, ''];
        }

        return [
            (int)round($max * (count($experience) - $incomplete) / count($experience)),
            $max,
            self::plural($incomplete, 'role is', 'roles are')
                . ' missing a job title, employer or start date — a gap reads as something hidden.',
        ];
    }

    /** @param list<array<string,mixed>> $experience @return array{0:int,1:int,2:string} */
    private function bulletCheck(array $experience): array
    {
        $max = self::WEIGHTS['bullets'];
        $bullets = [];
        foreach ($experience as $role) {
            foreach ((array)($role['bullets'] ?? []) as $bullet) {
                $bullets[] = (string)$bullet;
            }
        }
        if ($bullets === []) {
            return [0, $max, 'Describe what you did in each role as two to four bullet points.'];
        }

        $weak = 0;
        foreach ($bullets as $bullet) {
            $first = strtolower(strtok(trim($bullet), " \t"));
            if ($first === false || !in_array(rtrim($first, '.,:'), self::ACTION_VERBS, true)) {
                $weak++;
            }
        }
        if ($weak === 0) {
            return [$max, $max, ''];
        }

        return [
            (int)round($max * (count($bullets) - $weak) / count($bullets)),
            $max,
            self::plural($weak, 'bullet does', 'bullets do')
                . ' not start with an action verb — "Developed", "Validated", "Led" rather than'
                . ' "Responsible for" or "Worked on".',
        ];
    }

    /** @param list<array<string,mixed>> $experience @return array{0:int,1:int,2:string} */
    private function quantifiedCheck(array $experience): array
    {
        $max = self::WEIGHTS['quantified'];
        $bullets = [];
        foreach ($experience as $role) {
            foreach ((array)($role['bullets'] ?? []) as $bullet) {
                $bullets[] = (string)$bullet;
            }
        }
        if ($bullets === []) {
            return [0, $max, 'Add bullet points describing each role, with a figure where you have one.'];
        }

        $withNumbers = 0;
        foreach ($bullets as $bullet) {
            if (preg_match('/\d/', $bullet)) {
                $withNumbers++;
            }
        }
        // A third is the bar: insisting every line carries a number produces invented ones,
        // which is worse than a plain description.
        $target = max(1, (int)ceil(count($bullets) / 3));
        if ($withNumbers >= $target) {
            return [$max, $max, ''];
        }

        return [
            (int)round($max * $withNumbers / $target),
            $max,
            'Put a figure in at least ' . $target . ' of your bullets — a count, a percentage,'
                . ' a throughput. Only where you have a real one; an invented figure is worse than none.',
        ];
    }

    /** @param list<array<string,mixed>> $education @return array{0:int,1:int,2:string} */
    private function educationCheck(array $education): array
    {
        $max = self::WEIGHTS['education'];
        if ($education === []) {
            return [0, $max, 'Add your education: qualification, institution and the year you finished.'];
        }
        foreach ($education as $entry) {
            if (trim((string)($entry['institution'] ?? '')) === '' || (string)($entry['ended_on'] ?? '') === '') {
                return [(int)round($max / 2), $max, 'Give the institution and completion year for each qualification.'];
            }
        }

        return [$max, $max, ''];
    }

    /** @param list<string> $skills @return array{0:int,1:int,2:string} */
    private function skillsCheck(array $skills): array
    {
        $max = self::WEIGHTS['skills'];
        $count = count($skills);
        if ($count >= 6) {
            return [$max, $max, ''];
        }
        if ($count === 0) {
            return [0, $max, 'List your skills — the techniques, instruments and software you have actually used.'];
        }

        return [
            (int)round($max * $count / 6),
            $max,
            'List a few more skills (six or so): the named techniques, instruments and software you have used.',
        ];
    }

    /**
     * Every role carries at least one bullet.
     *
     * This replaced a word-count check, which was a mistake worth recording: total length
     * says nothing the summary, bullet, skills and experience checks do not already say,
     * and scoring it marks a tight, complete resume down for being exactly as long as it
     * should be. What those checks genuinely miss is a role listed with nothing under it —
     * the reader cannot tell whether it was a month or four years.
     *
     * @param list<array<string,mixed>> $experience
     * @return array{0:int,1:int,2:string}
     */
    private function describedCheck(array $experience): array
    {
        $max = self::WEIGHTS['described'];
        if ($experience === []) {
            return [0, $max, 'Add your work experience and describe each role.'];
        }

        $bare = [];
        foreach ($experience as $role) {
            if ((array)($role['bullets'] ?? []) === []) {
                $title = trim((string)($role['title'] ?? '')) ?: trim((string)($role['employer'] ?? ''));
                $bare[] = $title !== '' ? $title : 'one role';
            }
        }
        if ($bare === []) {
            return [$max, $max, ''];
        }

        return [
            (int)round($max * (count($experience) - count($bare)) / count($experience)),
            $max,
            'Add at least one line describing ' . self::join($bare)
                . ' — a role with nothing under it tells a reader nothing.',
        ];
    }

    /** @param list<string> $items */
    private static function join(array $items): string
    {
        if (count($items) === 1) {
            return $items[0];
        }
        $last = array_pop($items);

        return implode(', ', $items) . ' and ' . $last;
    }

    private static function plural(int $n, string $singular, string $plural): string
    {
        return $n . ' ' . ($n === 1 ? $singular : $plural);
    }
}
