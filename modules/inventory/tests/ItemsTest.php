<?php

declare(strict_types=1);

namespace Platform\Inventory\Tests;

final class ItemsTest extends TestCase
{
    public function testItemsAreInternalUnlessPublishedDeliberately(): void
    {
        $itemId = $this->item();
        // Anything that has to be opted into cannot be published by forgetting a field.
        self::assertSame('internal', $this->items->find($itemId)['visibility']);
        self::assertCount(0, $this->items->publicCatalogue());
    }

    public function testPublishingPutsAnItemInTheExternalCatalogue(): void
    {
        $itemId = $this->item('AB-100', ['visibility' => 'public', 'list_price_minor' => 450000]);
        $catalogue = $this->items->publicCatalogue();

        self::assertCount(1, $catalogue);
        self::assertSame('AB-100', $catalogue[0]['sku']);
        self::assertSame(450000, (int)$catalogue[0]['list_price_minor']);
    }

    public function testTheCatalogueExposesNamedColumnsOnly(): void
    {
        // The guard against a later migration adding a cost, margin or supplier column and
        // silently publishing it. The first person to notice would be a customer.
        $this->item('AB-100', ['visibility' => 'public']);
        $row = $this->items->publicCatalogue()[0];

        foreach (['reorder_level', 'reorder_quantity', 'tracks_batches', 'visibility', 'active'] as $internal) {
            self::assertArrayNotHasKey($internal, $row);
        }
        self::assertArrayHasKey('name', $row);
        self::assertArrayHasKey('list_price_minor', $row);
    }

    public function testAnInternalItemIsNotReachableBySlug(): void
    {
        $itemId = $this->item();
        $slug = (string)$this->items->find($itemId)['slug'];

        // Guessing the URL of an unpublished product must not work.
        self::assertNull($this->items->publicItem($slug));
        $this->items->update($itemId, ['visibility' => 'public']);
        self::assertNotNull($this->items->publicItem($slug));
    }

    public function testAnInactiveItemLeavesTheCatalogue(): void
    {
        $itemId = $this->item('AB-100', ['visibility' => 'public']);
        $this->items->update($itemId, ['active' => 0]);
        self::assertCount(0, $this->items->publicCatalogue());
        self::assertNull($this->items->publicItem((string)$this->items->find($itemId)['slug']));
    }

    public function testAvailabilityIsABandNotACount(): void
    {
        $itemId = $this->item('AB-100', ['visibility' => 'public']);

        // Publishing an exact count tells competitors the size of the business, makes every
        // stock correction visible, and promises a precision a shelf count cannot keep.
        self::assertSame('made-to-order', $this->items->availabilityLabel($itemId, $this->stock));
        $this->receive($itemId, 3);
        self::assertSame('low-stock', $this->items->availabilityLabel($itemId, $this->stock));
        $this->receive($itemId, 20);
        self::assertSame('in-stock', $this->items->availabilityLabel($itemId, $this->stock));
    }

    public function testADuplicateSkuIsRefused(): void
    {
        $this->item('AB-100');
        [$id, $errors] = $this->items->create(['sku' => 'ab-100', 'name' => 'Something else']);

        // The SKU is what a purchase order and a goods-in note are matched on; two items
        // sharing one means stock is booked against the wrong thing.
        self::assertNull($id);
        self::assertArrayHasKey('sku', $errors);
    }

    public function testSkuIsUpperCased(): void
    {
        [$id] = $this->items->create(['sku' => ' ab-100 ', 'name' => 'A thing']);
        self::assertSame('AB-100', $this->items->find((int)$id)['sku']);
        self::assertNotNull($this->items->findBySku('ab-100'));
    }

    public function testSkuAndNameAreRequired(): void
    {
        [$id, $errors] = $this->items->create([]);
        self::assertNull($id);
        self::assertArrayHasKey('sku', $errors);
        self::assertArrayHasKey('name', $errors);
    }

    public function testAnInvalidVisibilityIsRefusedRatherThanDefaultedOnUpdate(): void
    {
        $itemId = $this->item();
        // On create an unknown value falls back to internal (the safe direction); on update
        // it is refused, because silently changing what the caller asked for could publish
        // something.
        self::assertArrayHasKey('visibility', $this->items->update($itemId, ['visibility' => 'semi-public']));
        self::assertSame('internal', $this->items->find($itemId)['visibility']);
    }

    public function testSlugsAreUnique(): void
    {
        [$first] = $this->items->create(['sku' => 'A-1', 'name' => 'Assay buffer']);
        [$second] = $this->items->create(['sku' => 'A-2', 'name' => 'Assay buffer']);
        self::assertSame('assay-buffer', $this->items->find((int)$first)['slug']);
        self::assertSame('assay-buffer-2', $this->items->find((int)$second)['slug']);
    }

    public function testCatalogueSearchTreatsWildcardsLiterally(): void
    {
        $this->items->create(['sku' => 'P-1', 'name' => '100% Pure reagent', 'visibility' => 'public']);
        $this->items->create(['sku' => 'B-1', 'name' => 'Assay buffer', 'visibility' => 'public']);

        self::assertCount(1, $this->items->publicCatalogue('100%'));
        self::assertCount(0, $this->items->publicCatalogue('%buffer%'));
        self::assertCount(1, $this->items->publicCatalogue('buffer'));
    }

    public function testCategoriesCanBeListedForThePublicCatalogueAlone(): void
    {
        $this->items->create(['sku' => 'A-1', 'name' => 'A', 'category' => 'Antibodies', 'visibility' => 'public']);
        $this->items->create(['sku' => 'B-1', 'name' => 'B', 'category' => 'Internal supplies']);

        self::assertSame(['Antibodies', 'Internal supplies'], $this->items->categories());
        self::assertSame(['Antibodies'], $this->items->categories(true));
    }

    public function testADuplicateBatchNumberForOneItemIsRefused(): void
    {
        $itemId = $this->item('BT-1', ['tracks_batches' => 1]);
        self::assertNotNull($this->items->addBatch($itemId, 'LOT-1'));
        // Two batches with one number cannot be told apart in a recall.
        self::assertNull($this->items->addBatch($itemId, 'LOT-1'));
    }

    public function testTheSameBatchNumberMayExistForDifferentItems(): void
    {
        $a = $this->item('A-1', ['tracks_batches' => 1]);
        $b = $this->item('B-1', ['tracks_batches' => 1]);
        // Suppliers number their own lots; two products can share a lot number.
        self::assertNotNull($this->items->addBatch($a, 'LOT-1'));
        self::assertNotNull($this->items->addBatch($b, 'LOT-1'));
    }

    public function testAnInvalidExpiryDateIsStoredAsNoneRatherThanAWrongDate(): void
    {
        $itemId = $this->item('BT-1', ['tracks_batches' => 1]);
        $batchId = (int)$this->items->addBatch($itemId, 'LOT-1', 'next June');
        self::assertNull($this->db->value('SELECT expires_on FROM inv_batches WHERE id = ?', [$batchId]));
    }

    public function testDeletingAnItemCascadesToItsMovementsAndBatches(): void
    {
        $itemId = $this->item('BT-1', ['tracks_batches' => 1]);
        $batchId = (int)$this->items->addBatch($itemId, 'LOT-1');
        $this->receive($itemId, 5, $this->store, $batchId);

        $this->db->delete('inv_items', ['id' => $itemId]);
        self::assertSame(0, (int)$this->db->value('SELECT COUNT(*) FROM inv_movements'));
        self::assertSame(0, (int)$this->db->value('SELECT COUNT(*) FROM inv_batches'));
        self::assertSame(0, (int)$this->db->value('SELECT COUNT(*) FROM inv_stock_cache'));
    }
}
