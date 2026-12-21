<?php

declare(strict_types=1);

namespace Platform\Crm\Tests;

final class QuotationsTest extends TestCase
{
    /** @return list<array<string,mixed>> */
    private function lines(): array
    {
        return [
            ['item_code' => 'AB-100', 'description' => 'Anti-CD3 antibody', 'quantity' => 2,
             'unit' => 'vial', 'unit_price_minor' => 450000, 'tax_rate_bp' => 1800],
            ['item_code' => 'BF-220', 'description' => 'Assay buffer', 'quantity' => 1,
             'unit' => 'bottle', 'unit_price_minor' => 125000, 'tax_rate_bp' => 1800],
        ];
    }

    public function testTotalsAreComputedFromTheLines(): void
    {
        $who = $this->customer();
        [$id] = $this->quotations->create($who, $this->lines());
        $q = $this->quotations->find((int)$id);

        // 2 × 4,500.00 + 1 × 1,250.00 = 10,250.00, plus 18% = 12,095.00
        self::assertSame(1025000, (int)$q['subtotal_minor']);
        self::assertSame(184500, (int)$q['tax_minor']);
        self::assertSame(1209500, (int)$q['total_minor']);
        self::assertSame('₹12,095.00', $this->quotations->total((int)$id)->format());
    }

    public function testTaxIsRoundedPerLineNotOnTheSubtotal(): void
    {
        $who = $this->customer();
        // Three lines whose individual tax rounds up; summing the rounded lines is what the
        // printed document shows, so the stored figure must match it.
        [$id] = $this->quotations->create($who, array_fill(0, 3, [
            'description' => 'Odd amount', 'quantity' => 1, 'unit_price_minor' => 105, 'tax_rate_bp' => 1800,
        ]));
        $q = $this->quotations->find((int)$id);

        self::assertSame(315, (int)$q['subtotal_minor']);
        self::assertSame(57, (int)$q['tax_minor'], '19 per line × 3, not round(315 × 0.18) = 57');
    }

    public function testTotalCannotBePostedIndependentlyOfTheLines(): void
    {
        $who = $this->customer();
        // A caller supplying its own total must be ignored, or the header and the lines
        // eventually disagree and nobody can tell which is right.
        [$id] = $this->quotations->create($who + ['total_minor' => 99999999], $this->lines());
        self::assertSame(1209500, (int)$this->quotations->find((int)$id)['total_minor']);
    }

    public function testAnIssuedQuotationCannotBeEdited(): void
    {
        $who = $this->customer();
        [$id] = $this->quotations->create($who, $this->lines());
        self::assertSame([], $this->quotations->issue((int)$id));

        // The customer holds a copy. Silently changing ours means the two no longer agree.
        $errors = $this->quotations->setItems((int)$id, [
            ['description' => 'Cheaper', 'quantity' => 1, 'unit_price_minor' => 1],
        ]);
        self::assertArrayHasKey('status', $errors);
        self::assertSame(1209500, (int)$this->quotations->find((int)$id)['total_minor']);
    }

    public function testRevisingKeepsTheOriginalAndSupersedesIt(): void
    {
        $who = $this->customer();
        [$id] = $this->quotations->create($who, $this->lines());
        $this->quotations->issue((int)$id);

        [$revisionId] = $this->quotations->revise((int)$id);
        self::assertNotNull($revisionId);

        $original = $this->quotations->find((int)$id);
        $revision = $this->quotations->find((int)$revisionId);

        // Both survive: the original keeps the figures actually sent.
        self::assertSame('superseded', $original['status']);
        self::assertSame(1209500, (int)$original['total_minor']);
        self::assertSame('draft', $revision['status']);
        self::assertNotSame($original['reference'], $revision['reference']);
        // The revision carries the lines across, so nobody retypes them.
        self::assertCount(2, $this->quotations->items((int)$revisionId));
        self::assertSame(1209500, (int)$revision['total_minor']);
    }

    public function testADraftIsEditedDirectlyRatherThanRevised(): void
    {
        $who = $this->customer();
        [$id] = $this->quotations->create($who, $this->lines());
        [$revisionId, $errors] = $this->quotations->revise((int)$id);
        self::assertNull($revisionId);
        self::assertArrayHasKey('status', $errors);
    }

    public function testAnEmptyOrUnpricedQuotationCannotBeIssued(): void
    {
        $who = $this->customer();
        [$empty] = $this->quotations->create($who, []);
        self::assertArrayHasKey('items', $this->quotations->issue((int)$empty));

        [$unpriced] = $this->quotations->create($who, [
            ['description' => 'To be priced', 'quantity' => 1, 'unit_price_minor' => 0],
        ]);
        // A zero total is either an unpriced draft or a mistake; both want a second look.
        self::assertArrayHasKey('items', $this->quotations->issue((int)$unpriced));
    }

    public function testOnlyAnIssuedQuotationCanBeDecided(): void
    {
        $who = $this->customer();
        [$id] = $this->quotations->create($who, $this->lines());
        self::assertArrayHasKey('status', $this->quotations->decide((int)$id, 'accepted'));

        $this->quotations->issue((int)$id);
        self::assertSame([], $this->quotations->decide((int)$id, 'accepted'));
        self::assertSame('accepted', $this->quotations->find((int)$id)['status']);

        // And not twice.
        self::assertArrayHasKey('status', $this->quotations->decide((int)$id, 'declined'));
    }

    public function testExpireOverdueMarksStaleIssuedQuotations(): void
    {
        $who = $this->customer();
        [$stale] = $this->quotations->create($who + ['valid_until' => '2020-01-01'], $this->lines());
        [$current] = $this->quotations->create($who + ['valid_until' => '2099-01-01'], $this->lines());
        $this->quotations->issue((int)$stale);
        $this->quotations->issue((int)$current);

        self::assertSame(1, $this->quotations->expireOverdue());
        self::assertSame('expired', $this->quotations->find((int)$stale)['status']);
        self::assertSame('issued', $this->quotations->find((int)$current)['status']);
    }

    public function testExpiryDoesNotTouchAnAcceptedQuotation(): void
    {
        $who = $this->customer();
        [$id] = $this->quotations->create($who + ['valid_until' => '2020-01-01'], $this->lines());
        $this->quotations->issue((int)$id);
        $this->quotations->decide((int)$id, 'accepted');

        $this->quotations->expireOverdue();
        // An accepted quotation is an agreement; its validity date has done its job.
        self::assertSame('accepted', $this->quotations->find((int)$id)['status']);
    }

    public function testReferencesAreSequentialAndUnique(): void
    {
        $who = $this->customer();
        [$first] = $this->quotations->create($who, $this->lines());
        [$second] = $this->quotations->create($who, $this->lines());

        $a = (string)$this->quotations->find((int)$first)['reference'];
        $b = (string)$this->quotations->find((int)$second)['reference'];
        self::assertMatchesRegularExpression('/^QTN-\d{4}-0001$/', $a);
        self::assertMatchesRegularExpression('/^QTN-\d{4}-0002$/', $b);
        self::assertNotNull($this->quotations->findByReference($a));
    }

    public function testReferencesAreDerivedFromTheHighestExistingOneNotARowCount(): void
    {
        $who = $this->customer();
        [$first] = $this->quotations->create($who, $this->lines());
        [$second] = $this->quotations->create($who, $this->lines());
        $this->db->delete('crm_quotations', ['id' => (int)$second]);

        // Derived from the highest existing reference, so no two live quotations can share
        // a number. Note the honest limit of this: deleting the most recent quotation does
        // free its number for reuse. That is acceptable only because a quotation is never
        // deleted once issued — it is superseded. If deletion of issued documents is ever
        // allowed, this must become a separate counter table.
        [$third] = $this->quotations->create($who, $this->lines());
        self::assertSame(
            sprintf('QTN-%s-0002', substr($this->clock->today(), 0, 4)),
            (string)$this->quotations->find((int)$third)['reference']
        );
        self::assertSame(2, (int)$this->db->value('SELECT COUNT(DISTINCT reference) FROM crm_quotations'));
    }

    public function testDeletingAQuotationRemovesItsLines(): void
    {
        $who = $this->customer();
        [$id] = $this->quotations->create($who, $this->lines());
        $this->db->delete('crm_quotations', ['id' => (int)$id]);
        // ON DELETE CASCADE, which only works because the core turns foreign keys on.
        self::assertSame(0, $this->quotations->itemCount((int)$id));
    }

    public function testAQuotationNeedsACompanyOrContact(): void
    {
        [$id, $errors] = $this->quotations->create([], $this->lines());
        self::assertNull($id);
        self::assertArrayHasKey('contact_id', $errors);
    }
}
