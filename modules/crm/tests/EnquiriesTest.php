<?php

declare(strict_types=1);

namespace Platform\Crm\Tests;

final class EnquiriesTest extends TestCase
{
    public function testCreateWithItems(): void
    {
        $who = $this->customer();
        [$id, $errors] = $this->enquiries->create(
            $who + ['subject' => 'Antibody pricing', 'body' => 'Please quote for 2 vials.'],
            [['item_code' => 'AB-100', 'description' => 'Anti-CD3', 'quantity' => 2, 'unit' => 'vial']]
        );

        self::assertSame([], $errors);
        self::assertCount(1, $this->enquiries->items((int)$id));
        self::assertSame('new', $this->enquiries->find((int)$id)['stage']);
    }

    public function testSubjectFallsBackToAnExcerptOfTheBody(): void
    {
        $who = $this->customer();
        [$id] = $this->enquiries->create($who + ['body' => 'We need a quotation for assay buffer, 5 bottles.']);
        // A list of enquiries with blank subjects is unusable; the body always has something.
        self::assertStringContainsString('assay buffer', (string)$this->enquiries->find((int)$id)['subject']);
    }

    public function testAnEnquiryNeedsSomebodyToReplyTo(): void
    {
        [$id, $errors] = $this->enquiries->create(['subject' => 'Hello']);
        self::assertNull($id);
        self::assertArrayHasKey('contact_id', $errors);
    }

    public function testAnEnquiryNeedsToSayWhatItIsAbout(): void
    {
        [$id, $errors] = $this->enquiries->create($this->customer());
        self::assertNull($id);
        self::assertArrayHasKey('subject', $errors);
    }

    public function testStageMustBeOneOfTheFixedList(): void
    {
        $who = $this->customer();
        [$id] = $this->enquiries->create($who + ['subject' => 'Pricing']);
        // Free-text stages cannot be counted and turn one column into three.
        self::assertArrayHasKey('stage', $this->enquiries->move((int)$id, 'Quote Sent'));
        self::assertSame('new', $this->enquiries->find((int)$id)['stage']);
    }

    public function testLosingAnEnquiryRequiresAReason(): void
    {
        $who = $this->customer();
        [$id] = $this->enquiries->create($who + ['subject' => 'Pricing']);

        // A lost enquiry with no reason teaches nothing, and the reason is never
        // recovered later.
        self::assertArrayHasKey('closed_reason', $this->enquiries->move((int)$id, 'lost'));
        self::assertSame([], $this->enquiries->move((int)$id, 'lost', 'Price too high'));
        self::assertSame('Price too high', $this->enquiries->find((int)$id)['closed_reason']);
        self::assertNotNull($this->enquiries->find((int)$id)['closed_at']);
    }

    public function testAClosedEnquiryCannotBeMovedWithoutReopening(): void
    {
        $who = $this->customer();
        [$id] = $this->enquiries->create($who + ['subject' => 'Pricing']);
        $this->enquiries->move((int)$id, 'won');

        // Otherwise a won figure in a report changes as a side effect of dragging a card.
        self::assertArrayHasKey('stage', $this->enquiries->move((int)$id, 'negotiating'));
        self::assertSame([], $this->enquiries->reopen((int)$id));
        self::assertSame('negotiating', $this->enquiries->find((int)$id)['stage']);
        self::assertNull($this->enquiries->find((int)$id)['closed_at']);
    }

    public function testReopeningMustLandInAnOpenStage(): void
    {
        $who = $this->customer();
        [$id] = $this->enquiries->create($who + ['subject' => 'Pricing']);
        $this->enquiries->move((int)$id, 'won');
        self::assertArrayHasKey('stage', $this->enquiries->reopen((int)$id, 'lost'));
    }

    public function testTheBoardShowsEveryOpenStageEvenWhenEmpty(): void
    {
        $who = $this->customer();
        [$id] = $this->enquiries->create($who + ['subject' => 'Pricing']);
        $board = $this->enquiries->board();

        // A missing column reads as "not measured"; an empty one reads as "nothing here".
        foreach (['new', 'qualifying', 'quoted', 'negotiating'] as $stage) {
            self::assertArrayHasKey($stage, $board);
        }
        self::assertCount(1, $board['new']);
        self::assertSame('Acme Instruments', $board['new'][0]['company_name']);
        // Closed stages are not columns on a pipeline board.
        self::assertArrayNotHasKey('won', $board);
    }

    public function testSummaryReportsEveryStageWithZeros(): void
    {
        $summary = $this->enquiries->summary();
        self::assertCount(6, $summary);
        self::assertSame(['count' => 0, 'value_minor' => 0], $summary['won']);
    }

    public function testSummaryTotalsValueByStage(): void
    {
        $who = $this->customer();
        foreach ([250000, 150000] as $value) {
            [$id] = $this->enquiries->create($who + ['subject' => 'Pricing', 'value_minor' => $value]);
        }
        self::assertSame(['count' => 2, 'value_minor' => 400000], $this->enquiries->summary()['new']);
    }

    public function testStaleFindsOpenEnquiriesNobodyHasTouched(): void
    {
        $who = $this->customer();
        [$old] = $this->enquiries->create($who + ['subject' => 'Going quiet']);
        [$fresh] = $this->enquiries->create($who + ['subject' => 'Just arrived']);
        $this->db->update('crm_enquiries', ['updated_at' => $this->clock->now(-86400 * 30)], ['id' => (int)$old]);

        $stale = $this->enquiries->stale(7);
        self::assertCount(1, $stale);
        self::assertSame((int)$old, (int)$stale[0]['id']);
        // The contact's address comes along, because the point of the query is to chase them.
        self::assertStringContainsString('@', (string)$stale[0]['contact_email']);
    }

    public function testStaleIgnoresClosedEnquiries(): void
    {
        $who = $this->customer();
        [$id] = $this->enquiries->create($who + ['subject' => 'Closed long ago']);
        $this->enquiries->move((int)$id, 'lost', 'No budget');
        $this->db->update('crm_enquiries', ['updated_at' => $this->clock->now(-86400 * 30)], ['id' => (int)$id]);

        self::assertCount(0, $this->enquiries->stale(7));
    }

    public function testBoardCanBeFilteredToOneOwner(): void
    {
        $who = $this->customer();
        $this->enquiries->create($who + ['subject' => 'Mine', 'owner_id' => 7]);
        $this->enquiries->create($who + ['subject' => 'Theirs', 'owner_id' => 8]);

        self::assertCount(1, $this->enquiries->board(7)['new']);
    }

    public function testReferencesAreSequential(): void
    {
        $who = $this->customer();
        [$first] = $this->enquiries->create($who + ['subject' => 'One']);
        [$second] = $this->enquiries->create($who + ['subject' => 'Two']);
        self::assertMatchesRegularExpression('/^ENQ-\d{4}-0001$/', (string)$this->enquiries->find((int)$first)['reference']);
        self::assertMatchesRegularExpression('/^ENQ-\d{4}-0002$/', (string)$this->enquiries->find((int)$second)['reference']);
    }

    public function testDeletingAnEnquiryRemovesItsItems(): void
    {
        $who = $this->customer();
        [$id] = $this->enquiries->create($who + ['subject' => 'Pricing'], [['description' => 'A thing']]);
        $this->db->delete('crm_enquiries', ['id' => (int)$id]);
        self::assertCount(0, $this->enquiries->items((int)$id));
    }

    public function testBlankItemRowsAreSkippedRatherThanStored(): void
    {
        $who = $this->customer();
        // A web form posting five item rows of which two are filled must not store three
        // blank lines that then print on the quotation.
        [$id] = $this->enquiries->create($who + ['subject' => 'Pricing'], [
            ['description' => 'Real line', 'quantity' => 1],
            ['description' => '', 'item_code' => '', 'quantity' => 1],
            ['description' => '  ', 'item_code' => '  '],
        ]);
        self::assertCount(1, $this->enquiries->items((int)$id));
    }
}
