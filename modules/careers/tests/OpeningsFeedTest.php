<?php

declare(strict_types=1);

namespace Platform\Careers\Tests;

final class OpeningsFeedTest extends TestCase
{
    /** @return list<array<string,mixed>> */
    private function batch(int $count = 2): array
    {
        $rows = [];
        for ($i = 1; $i <= $count; $i++) {
            $rows[] = [
                'title'     => "Scientist {$i}",
                'employer'  => "Institute {$i}",
                'location'  => 'Chennai',
                'summary'   => 'A research post.',
                'apply_url' => "https://example.org/jobs/{$i}",
                'closes_on' => $this->dateIn(20 + $i),
            ];
        }

        return $rows;
    }

    public function testAFeedRefreshReplacesThatSourcesRows(): void
    {
        [$stored, $errors] = $this->feed->replaceSource('gov-portal', $this->batch(3));
        self::assertSame([], $errors);
        self::assertSame(3, $stored);

        [$stored] = $this->feed->replaceSource('gov-portal', $this->batch(1));
        self::assertSame(1, $stored);
        self::assertSame(1, $this->feed->count('gov-portal'));
    }

    public function testAnEmptyFeedDoesNotEmptyThePublishedList(): void
    {
        $this->feed->replaceSource('gov-portal', $this->batch(3));

        // A source being down, renamed or reformatted looks exactly like "no jobs today"
        // from here, and the second reading empties the page.
        [$stored, $errors] = $this->feed->replaceSource('gov-portal', []);
        self::assertSame(0, $stored);
        self::assertArrayHasKey('rows', $errors);
        self::assertStringContainsString('left as it was', $errors['rows']);
        self::assertSame(3, $this->feed->count('gov-portal'), 'yesterday\'s rows survive');
    }

    public function testAFeedOfOnlyUnusableRowsIsTreatedAsEmpty(): void
    {
        $this->feed->replaceSource('gov-portal', $this->batch(2));

        // A reformatted feed yields rows that parse to nothing. That is a failure, not an
        // instruction to clear the page.
        [$stored, $errors] = $this->feed->replaceSource('gov-portal', [
            ['title' => '', 'apply_url' => ''],
            ['headline' => 'Wrong field names entirely'],
        ]);
        self::assertSame(0, $stored);
        self::assertArrayHasKey('rows', $errors);
        self::assertSame(2, $this->feed->count('gov-portal'));
    }

    public function testOneSourcesRefreshDoesNotTouchAnother(): void
    {
        $this->feed->replaceSource('gov-portal', $this->batch(2));
        $this->feed->replaceSource('institute-feed', [[
            'title' => 'Postdoctoral Fellow', 'employer' => 'A University',
            'apply_url' => 'https://example.edu/apply',
        ]]);

        $this->feed->replaceSource('gov-portal', $this->batch(1));
        // Replacing everything would let one feed's failure wipe another's rows.
        self::assertSame(1, $this->feed->count('gov-portal'));
        self::assertSame(1, $this->feed->count('institute-feed'));
    }

    public function testARowWithNoApplyUrlIsDropped(): void
    {
        [$stored] = $this->feed->replaceSource('gov-portal', [
            ['title' => 'Has a link', 'apply_url' => 'https://example.org/jobs/1'],
            ['title' => 'Nowhere to apply'],
        ]);
        // An aggregated listing with nowhere to send people is a dead end that wastes the
        // reader's time.
        self::assertSame(1, $stored);
    }

    public function testANonHttpApplyUrlIsRejected(): void
    {
        [$stored] = $this->feed->replaceSource('gov-portal', [
            ['title' => 'Dodgy', 'apply_url' => 'javascript:alert(document.cookie)'],
            ['title' => 'Also dodgy', 'apply_url' => 'data:text/html,<script>alert(1)</script>'],
            ['title' => 'Fine', 'apply_url' => 'https://example.org/jobs/1'],
        ]);
        // A feed is third-party content, and this field becomes a link on a page the
        // organisation's name is on.
        self::assertSame(1, $stored);
        self::assertSame('Fine', $this->feed->current()[0]['title']);
    }

    public function testHtmlInFeedContentIsStripped(): void
    {
        $this->feed->replaceSource('gov-portal', [[
            'title'     => 'Scientist <script>alert(1)</script>',
            'summary'   => 'A <b>research</b> post.',
            'apply_url' => 'https://example.org/jobs/1',
        ]]);
        $row = $this->feed->current()[0];
        self::assertSame('Scientist alert(1)', $row['title']);
        self::assertSame('A research post.', $row['summary']);
    }

    public function testAnUnreadableClosingDateIsDroppedRatherThanGuessed(): void
    {
        $this->feed->replaceSource('gov-portal', [[
            'title' => 'Scientist', 'apply_url' => 'https://example.org/jobs/1',
            'closes_on' => 'end of next month',
        ]]);
        // A wrong closing date either hides a live job or advertises a dead one.
        self::assertNull($this->feed->current()[0]['closes_on']);
    }

    public function testExpiredOpeningsAreExcludedFromTheCurrentList(): void
    {
        $this->feed->replaceSource('gov-portal', [
            ['title' => 'Live', 'apply_url' => 'https://example.org/1', 'closes_on' => $this->dateIn(10)],
            ['title' => 'Open ended', 'apply_url' => 'https://example.org/2'],
            ['title' => 'Expired', 'apply_url' => 'https://example.org/3', 'closes_on' => '2020-01-01'],
        ]);

        // Excluded in the query rather than left to the caller: an expired advertisement on
        // a careers page is worse than a shorter list.
        self::assertSame(['Live', 'Open ended'], array_column($this->feed->current(), 'title'));
        self::assertSame(3, $this->feed->count(), 'the row is still stored, just not shown');
    }

    public function testCurrentListIsOrderedBySoonestClosing(): void
    {
        $this->feed->replaceSource('gov-portal', [
            ['title' => 'Later', 'apply_url' => 'https://example.org/1', 'closes_on' => $this->dateIn(60)],
            ['title' => 'Undated', 'apply_url' => 'https://example.org/2'],
            ['title' => 'Soon', 'apply_url' => 'https://example.org/3', 'closes_on' => $this->dateIn(3)],
        ]);
        self::assertSame(['Soon', 'Later', 'Undated'], array_column($this->feed->current(), 'title'));
    }

    public function testADuplicateSlugSkipsTheRowRatherThanFailingTheRefresh(): void
    {
        // The same advertisement carried by two sources should not break the whole import.
        $this->feed->replaceSource('source-a', [[
            'title' => 'Scientist', 'employer' => 'Institute', 'apply_url' => 'https://example.org/1',
        ]]);
        [$stored, $errors] = $this->feed->replaceSource('source-b', [
            ['title' => 'Scientist', 'employer' => 'Institute', 'apply_url' => 'https://example.org/1'],
            ['title' => 'Analyst', 'employer' => 'Institute', 'apply_url' => 'https://example.org/2'],
        ]);
        self::assertSame([], $errors);
        self::assertSame(1, $stored, 'the duplicate is skipped, the other is kept');
    }

    public function testAnUnnamedSourceIsRefused(): void
    {
        [$stored, $errors] = $this->feed->replaceSource('  ', $this->batch(1));
        self::assertSame(0, $stored);
        self::assertArrayHasKey('source_key', $errors);
    }

    public function testLastFetchedReportsPerSource(): void
    {
        $this->feed->replaceSource('gov-portal', $this->batch(1));
        $fetched = $this->feed->lastFetched();
        // How a monitoring page tells a stale feed from an empty one.
        self::assertArrayHasKey('gov-portal', $fetched);
        self::assertSame($this->clock->now(), $fetched['gov-portal']);
    }

    public function testPruneExpiredRemovesOnlyPastRows(): void
    {
        $this->feed->replaceSource('gov-portal', [
            ['title' => 'Live', 'apply_url' => 'https://example.org/1', 'closes_on' => $this->dateIn(10)],
            ['title' => 'Expired', 'apply_url' => 'https://example.org/2', 'closes_on' => '2020-01-01'],
        ]);
        self::assertSame(1, $this->feed->pruneExpired());
        self::assertSame(1, $this->feed->count());
    }

    public function testFindBySlug(): void
    {
        $this->feed->replaceSource('gov-portal', [[
            'title' => 'Research Scientist', 'employer' => 'An Institute',
            'apply_url' => 'https://example.org/jobs/1',
        ]]);
        $slug = (string)$this->feed->current()[0]['slug'];
        self::assertNotNull($this->feed->find($slug));
        self::assertNull($this->feed->find('no-such-opening'));
    }
}
