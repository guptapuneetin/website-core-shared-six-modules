<?php

declare(strict_types=1);

namespace Platform\Inventory\Tests;

final class StockTest extends TestCase
{
    public function testOnHandIsSummedFromTheLedger(): void
    {
        $itemId = $this->item();
        $this->receive($itemId, 10);
        $this->stock->move(['item_id' => $itemId, 'location_id' => $this->store, 'quantity' => 3, 'kind' => 'issue']);

        self::assertSame(7, $this->stock->onHand($itemId));
        self::assertCount(2, $this->stock->history($itemId));
    }

    public function testQuantityIsGivenPositiveAndTheKindDecidesTheSign(): void
    {
        $itemId = $this->item();
        $this->receive($itemId, 10);
        $this->stock->move(['item_id' => $itemId, 'location_id' => $this->store, 'quantity' => 4, 'kind' => 'issue']);

        // A caller that has to remember to negate will one day receive stock as an issue.
        $history = $this->stock->history($itemId);
        self::assertSame(-4, (int)$history[0]['quantity']);
        self::assertSame(10, (int)$history[1]['quantity']);
    }

    public function testIssuingMoreThanIsHeldIsRefused(): void
    {
        $itemId = $this->item();
        $this->receive($itemId, 5);

        [$id, $errors] = $this->stock->move([
            'item_id' => $itemId, 'location_id' => $this->store, 'quantity' => 6, 'kind' => 'issue',
        ]);
        self::assertNull($id);
        self::assertArrayHasKey('quantity', $errors);
        self::assertSame(5, $this->stock->onHand($itemId), 'nothing was written');
    }

    public function testNegativeStockCanBeAllowedDeliberately(): void
    {
        // Some stores genuinely issue before the paperwork catches up. It must be a decision
        // at the call site, not the default.
        $itemId = $this->item();
        [$id] = $this->stock->move([
            'item_id' => $itemId, 'location_id' => $this->store, 'quantity' => 2,
            'kind' => 'issue', 'allow_negative' => true,
        ]);
        self::assertNotNull($id);
        self::assertSame(-2, $this->stock->onHand($itemId));
    }

    public function testStockIsCountedPerLocation(): void
    {
        $itemId = $this->item();
        $this->receive($itemId, 10, $this->store);
        $this->receive($itemId, 4, $this->lab);

        self::assertSame(14, $this->stock->onHand($itemId));
        self::assertSame(10, $this->stock->onHand($itemId, $this->store));
        self::assertSame([$this->store => 10, $this->lab => 4], $this->stock->byLocation($itemId));
    }

    public function testIssuingFromTheWrongLocationIsRefusedEvenWhenTotalStockIsEnough(): void
    {
        $itemId = $this->item();
        $this->receive($itemId, 10, $this->store);

        // 10 in the building, 0 on this shelf. The shelf is what matters to whoever is
        // standing in front of it.
        [$id, $errors] = $this->stock->move([
            'item_id' => $itemId, 'location_id' => $this->lab, 'quantity' => 1, 'kind' => 'issue',
        ]);
        self::assertNull($id);
        self::assertArrayHasKey('quantity', $errors);
    }

    public function testTransferMovesStockBetweenLocations(): void
    {
        $itemId = $this->item();
        $this->receive($itemId, 10, $this->store);

        self::assertSame([], $this->stock->transfer([
            'item_id' => $itemId, 'from_location_id' => $this->store,
            'to_location_id' => $this->lab, 'quantity' => 4, 'reference' => 'TRF-1',
        ]));

        self::assertSame(6, $this->stock->onHand($itemId, $this->store));
        self::assertSame(4, $this->stock->onHand($itemId, $this->lab));
        // Total is unchanged: a transfer moves stock, it does not create it.
        self::assertSame(10, $this->stock->onHand($itemId));
    }

    public function testAFailedTransferLeavesBothLocationsUntouched(): void
    {
        $itemId = $this->item();
        $this->receive($itemId, 2, $this->store);

        $errors = $this->stock->transfer([
            'item_id' => $itemId, 'from_location_id' => $this->store,
            'to_location_id' => $this->lab, 'quantity' => 5,
        ]);
        self::assertArrayHasKey('quantity', $errors);
        // Both halves in one transaction: a half-completed transfer destroys stock.
        self::assertSame(2, $this->stock->onHand($itemId, $this->store));
        self::assertSame(0, $this->stock->onHand($itemId, $this->lab));
    }

    public function testTransferToTheSameLocationIsRefused(): void
    {
        $itemId = $this->item();
        $this->receive($itemId, 5);
        self::assertArrayHasKey('to_location_id', $this->stock->transfer([
            'item_id' => $itemId, 'from_location_id' => $this->store,
            'to_location_id' => $this->store, 'quantity' => 1,
        ]));
    }

    public function testAMistakeIsCorrectedByReversalNotDeletion(): void
    {
        $itemId = $this->item();
        $this->receive($itemId, 100);
        $movementId = (int)$this->stock->history($itemId)[0]['id'];

        [$reversalId, $errors] = $this->stock->reverse($movementId, 'Booked against the wrong item', 1);
        self::assertSame([], $errors);
        self::assertSame(0, $this->stock->onHand($itemId));

        // The original stays: editing it would leave the stock right and the story wrong,
        // and the story is what an audit asks for.
        $history = $this->stock->history($itemId);
        self::assertCount(2, $history);
        self::assertSame($movementId, (int)$history[0]['reverses_id']);
        self::assertSame(100, (int)$history[1]['quantity']);
    }

    public function testAMovementCannotBeReversedTwice(): void
    {
        $itemId = $this->item();
        $this->receive($itemId, 10);
        $movementId = (int)$this->stock->history($itemId)[0]['id'];
        $this->stock->reverse($movementId);

        [$id, $errors] = $this->stock->reverse($movementId);
        self::assertNull($id);
        self::assertArrayHasKey('id', $errors);
        self::assertSame(0, $this->stock->onHand($itemId));
    }

    public function testAnUnknownMovementTypeIsRefused(): void
    {
        $itemId = $this->item();
        [$id, $errors] = $this->stock->move([
            'item_id' => $itemId, 'location_id' => $this->store, 'quantity' => 1, 'kind' => 'borrowed-ish',
        ]);
        self::assertNull($id);
        self::assertArrayHasKey('kind', $errors);
    }

    public function testZeroQuantityIsRefused(): void
    {
        $itemId = $this->item();
        [$id, $errors] = $this->stock->move([
            'item_id' => $itemId, 'location_id' => $this->store, 'quantity' => 0, 'kind' => 'receipt',
        ]);
        self::assertNull($id);
        self::assertArrayHasKey('quantity', $errors);
    }

    public function testABatchTrackedItemRequiresABatch(): void
    {
        $itemId = $this->item('BT-1', ['tracks_batches' => 1]);
        [$id, $errors] = $this->stock->move([
            'item_id' => $itemId, 'location_id' => $this->store, 'quantity' => 5, 'kind' => 'receipt',
        ]);
        // Without a batch the item cannot be recalled or expiry-checked, which is the only
        // reason to track batches.
        self::assertNull($id);
        self::assertArrayHasKey('batch_id', $errors);
    }

    public function testABatchFromAnotherItemIsRefused(): void
    {
        $a = $this->item('A-1', ['tracks_batches' => 1]);
        $b = $this->item('B-1', ['tracks_batches' => 1]);
        $batchId = (int)$this->items->addBatch($b, 'LOT-9');

        [$id, $errors] = $this->stock->move([
            'item_id' => $a, 'location_id' => $this->store, 'quantity' => 1,
            'kind' => 'receipt', 'batch_id' => $batchId,
        ]);
        self::assertNull($id);
        self::assertArrayHasKey('batch_id', $errors);
    }

    public function testStockIsCountedPerBatch(): void
    {
        $itemId = $this->item('BT-1', ['tracks_batches' => 1]);
        $first = (int)$this->items->addBatch($itemId, 'LOT-1', '2026-06-30');
        $second = (int)$this->items->addBatch($itemId, 'LOT-2', '2027-06-30');
        $this->receive($itemId, 10, $this->store, $first);
        $this->receive($itemId, 5, $this->store, $second);

        self::assertSame(15, $this->stock->onHand($itemId));
        self::assertSame(10, $this->stock->onHand($itemId, $this->store, $first));
    }

    public function testBelowReorderLevel(): void
    {
        $low = $this->item('LOW-1', ['reorder_level' => 10, 'reorder_quantity' => 50]);
        $fine = $this->item('OK-1', ['reorder_level' => 10]);
        $untracked = $this->item('NO-1');
        $this->receive($low, 8);
        $this->receive($fine, 20);

        $report = $this->stock->belowReorderLevel();
        self::assertCount(1, $report);
        self::assertSame('LOW-1', $report[0]['sku']);
        self::assertSame(8, (int)$report[0]['on_hand']);
        self::assertSame(50, (int)$report[0]['reorder_quantity']);
    }

    public function testExpiringBatchesIgnoresEmptyOnes(): void
    {
        $itemId = $this->item('BT-1', ['tracks_batches' => 1]);
        $soon = (int)$this->items->addBatch($itemId, 'LOT-SOON', gmdate('Y-m-d', $this->clock->timestamp() + 30 * 86400));
        $empty = (int)$this->items->addBatch($itemId, 'LOT-EMPTY', gmdate('Y-m-d', $this->clock->timestamp() + 10 * 86400));
        $later = (int)$this->items->addBatch($itemId, 'LOT-LATER', gmdate('Y-m-d', $this->clock->timestamp() + 400 * 86400));
        $this->receive($itemId, 5, $this->store, $soon);
        $this->receive($itemId, 5, $this->store, $later);

        $expiring = $this->stock->expiringBatches(90);
        // A reminder about an empty expired batch is noise, and noise is what makes people
        // stop reading the report.
        self::assertCount(1, $expiring);
        self::assertSame('LOT-SOON', $expiring[0]['batch_no']);
    }

    public function testTheCacheCanAlwaysBeRebuiltFromTheLedger(): void
    {
        $itemId = $this->item();
        $this->receive($itemId, 10);

        // Corrupt the cache the way a bad deploy or a hand edit would.
        $this->db->update('inv_stock_cache', ['quantity' => 9999], ['item_id' => $itemId]);
        self::assertSame(10, $this->stock->onHand($itemId), 'on-hand never reads the cache');

        $this->stock->rebuildCache();
        self::assertSame(10, (int)$this->db->value(
            'SELECT quantity FROM inv_stock_cache WHERE item_id = ?',
            [$itemId]
        ));
    }

    public function testTheCacheIsUpdatedAsMovementsAreRecorded(): void
    {
        $itemId = $this->item();
        $this->receive($itemId, 10, $this->store);
        $this->receive($itemId, 4, $this->lab);

        self::assertSame(10, (int)$this->db->value(
            'SELECT quantity FROM inv_stock_cache WHERE item_id = ? AND location_id = ?',
            [$itemId, $this->store]
        ));
        self::assertSame(2, (int)$this->db->value('SELECT COUNT(*) FROM inv_stock_cache'));
    }

    public function testAnInactiveLocationCannotReceiveStock(): void
    {
        $itemId = $this->item();
        $closed = $this->db->insert('inv_locations', ['code' => 'OLD', 'name' => 'Closed store', 'active' => 0]);
        [$id, $errors] = $this->stock->move([
            'item_id' => $itemId, 'location_id' => $closed, 'quantity' => 1, 'kind' => 'receipt',
        ]);
        self::assertNull($id);
        self::assertArrayHasKey('location_id', $errors);
    }
}
