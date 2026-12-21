# platform/inventory

Stock control for internal stores and the external, customer-facing catalogue. Built on
[`platform/core`](../../core).

## Install

```bash
composer require platform/inventory
php bin/migrate.php config.php
```

## Using it

```php
use Platform\Core\App;
use Platform\Inventory\{Items, Stock};

$app = App::boot(__DIR__ . '/config.php');
$items = new Items($app->db(), $app->clock);
$stock = new Stock($app->db(), $app->clock);

$app->db()->insert('inv_locations', ['code' => 'STORE', 'name' => 'Main store', 'active' => 1]);

[$itemId] = $items->create([
    'sku' => 'AB-100', 'name' => 'Anti-CD3 antibody', 'unit' => 'vial',
    'reorder_level' => 10, 'reorder_quantity' => 50,
]);

$stock->move(['item_id' => $itemId, 'location_id' => $storeId, 'quantity' => 25, 'kind' => 'receipt']);
$stock->move(['item_id' => $itemId, 'location_id' => $storeId, 'quantity' => 2,  'kind' => 'issue']);
$stock->onHand($itemId);  // 23
```

## The decisions worth knowing

**Stock on hand is not a stored number.** It is the sum of an append-only ledger of
movements. A stored quantity written by receipts, issues, returns and corrections eventually
disagrees with the shelf, and when it does there is no way to find out where it went wrong.
A ledger can be read back movement by movement. `inv_stock_cache` is a performance cache,
rebuilt from the ledger with `rebuildCache()`, and `onHand()` never reads it.

**A mistake is corrected by reversal, never by editing or deleting a movement.**
`reverse()` writes the opposite movement pointing at the original. Editing would leave the
stock right and the story wrong, and the story is what an audit asks for. A movement cannot
be reversed twice.

**Quantities are always given positive; the movement kind decides the sign.** A caller that
has to remember to negate will one day receive stock as an issue.

**The stock check and the write are one transaction.** Separately, two issues racing can
both see enough stock and both take it. Negative stock is possible but only with an explicit
`allow_negative` at the call site — some stores genuinely issue before the paperwork catches
up, and that has to be a decision, not a default.

**A transfer is two movements in one transaction**, not a row with a from and a to. Each
location's balance stays a plain sum over its own rows; a transfer that exists as a special
case has to be handled by every query that counts stock. If either half fails, neither
happens — a half-completed transfer destroys stock.

**Stock is counted per location, and issuing from the wrong one is refused even when total
stock is enough.** Ten in the building and none on this shelf is a refusal for whoever is
standing in front of the shelf.

**Internal and external are one `visibility` field, not two sets of tables.** The same
physical item is both a stores record and a catalogue entry; two copies drift apart. Items
are `internal` by default, so nothing is published by forgetting a field.

**`publicCatalogue()` selects named columns, never `SELECT *`.** A later migration adding a
cost, margin or supplier column would otherwise start publishing it, and the first person to
notice would be a customer. This is tested.

**Published availability is a band, not a count** (`in-stock`, `low-stock`,
`made-to-order`). An exact figure tells competitors the size of the business, makes every
stock correction visible, and promises a precision a shelf count cannot keep.

**Batch-tracked items refuse a movement without a batch**, and a batch from another item is
refused. Without that the item cannot be recalled or expiry-checked, which is the only
reason to track batches at all.

## Scheduled tasks

```php
$stock->belowReorderLevel();      // what to order
$stock->expiringBatches(90);      // only batches that still have stock
$stock->rebuildCache();           // after a bulk import or a suspected cache problem
```

`expiringBatches()` ignores empty batches on purpose: a reminder about an empty expired batch
is noise, and noise is what makes people stop reading the report.

## Tests

```bash
composer test        # PHPUnit
php tests/run.php    # plain PHP (expects the core at ../../core)
```

38 tests covering the ledger, reversal, transfers under failure, per-location and per-batch
balances, reorder and expiry reports, cache rebuilds, and the public-catalogue column
contract.
