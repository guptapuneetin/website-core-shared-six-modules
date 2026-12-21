<?php

declare(strict_types=1);

namespace Platform\ResumeBuilder\Tests;

use Platform\ResumeBuilder\Resume;

final class ResumeTest extends TestCase
{
    public function testFieldAliasesFromDifferentSourcesNormaliseToOneShape(): void
    {
        // A typed form, an upload parser and an import each have their own field names.
        // Normalising once here means nothing downstream has to guess.
        $resume = Resume::fromArray([
            'contact'    => ['full_name' => 'Priya Nair', 'mobile' => '+91 98100 00000'],
            'experience' => [['role' => 'Analyst', 'company' => 'Serum Analytics', 'from' => '2022-04']],
            'education'  => [['degree' => 'M.Sc.', 'university' => 'SPPU', 'to' => '2021']],
        ]);

        self::assertSame('Priya Nair', $resume->name());
        self::assertSame('+91 98100 00000', $resume->section('contact')['phone']);
        self::assertSame('Analyst', $resume->section('experience')[0]['title']);
        self::assertSame('Serum Analytics', $resume->section('experience')[0]['employer']);
        self::assertSame('SPPU', $resume->section('education')[0]['institution']);
    }

    public function testSkillsMayArriveAsACommaSeparatedString(): void
    {
        $resume = Resume::fromArray(['skills' => 'ELISA, Western blot , ELISA']);
        // Duplicates removed: a form and a parser can both contribute the same skill.
        self::assertSame(['ELISA', 'Western blot'], $resume->section('skills'));
    }

    public function testHtmlIsStrippedAtTheBoundary(): void
    {
        $resume = Resume::fromArray([
            'contact' => ['name' => '<script>alert(1)</script>Priya'],
            'summary' => 'Normal <b>text</b> here',
        ]);
        // Stripped here rather than trusted to every renderer, PDF generator and export.
        self::assertSame('alert(1)Priya', $resume->name());
        self::assertSame('Normal text here', $resume->data['summary']);
    }

    public function testAJavascriptWebsiteLinkIsDropped(): void
    {
        $resume = Resume::fromArray(['contact' => ['website' => 'javascript:alert(1)']]);
        // A javascript: link in a CV becomes a click-through XSS on whatever renders it.
        self::assertSame('', $resume->section('contact')['website']);
    }

    public function testAValidWebsiteIsKept(): void
    {
        $resume = Resume::fromArray(['contact' => ['website' => 'https://example.com/priya']]);
        self::assertSame('https://example.com/priya', $resume->section('contact')['website']);
    }

    public function testDatesKeepTheGranularityPeopleActuallyWrite(): void
    {
        $resume = Resume::fromArray(['experience' => [
            ['title' => 'A', 'started_on' => '2022-04-15', 'ended_on' => '2023'],
            ['title' => 'B', 'started_on' => 'summer 2020'],
        ]]);
        // A full date would invent a day nobody supplied and then show it back to them.
        self::assertSame('2022-04', $resume->section('experience')[0]['started_on']);
        self::assertSame('2023', $resume->section('experience')[0]['ended_on']);
        self::assertSame('', $resume->section('experience')[1]['started_on']);
    }

    public function testEmptyRowsFromAFormAreDropped(): void
    {
        // A form posting five blank role rows must not store five empty roles that then
        // print on the resume.
        $resume = Resume::fromArray(['experience' => [
            ['title' => 'Analyst', 'employer' => 'Serum Analytics'],
            ['title' => '', 'employer' => ''],
            ['title' => '  ', 'employer' => '  '],
            'not even an array',
        ]]);
        self::assertCount(1, $resume->section('experience'));
    }

    public function testJsonRoundTrip(): void
    {
        $original = $this->completeResume();
        $restored = Resume::fromJson($original->toJson());
        self::assertSame($original->data, $restored->data);
    }

    public function testMalformedJsonBecomesAnEmptyResumeRatherThanAnError(): void
    {
        // A truncated or corrupted row should render an empty form, not a 500.
        $resume = Resume::fromJson('{not json');
        self::assertSame('', $resume->name());
        self::assertSame([], $resume->section('experience'));
    }

    public function testSuggestedTitleComesFromTheResumeRatherThanBeingAskedFor(): void
    {
        self::assertSame('Priya Nair — Research Associate', $this->completeResume()->suggestedTitle());
        self::assertSame('Untitled resume', Resume::fromArray([])->suggestedTitle());
    }

    public function testUnboundedListsAreCapped(): void
    {
        // A scripted post of ten thousand skills must not become a row that fills the disk.
        $resume = Resume::fromArray(['skills' => array_map(fn(int $i): string => "Skill {$i}", range(1, 500))]);
        self::assertCount(60, $resume->section('skills'));
    }
}
