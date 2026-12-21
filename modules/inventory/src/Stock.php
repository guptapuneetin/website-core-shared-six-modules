<?php

declare(strict_types=1);

namespace Platform\Inventory;

use Platform\Core\Database\Connection;
use Platform\Core\Support\Clock;

/**
 * Stock movements and the balances derived from them.
 *
 * The ledger is the authority. `onHand()` sums it; the cache table is a performance
 * convenience that is rebuilt from the same sum and is never trusted over it. This costs a
 * little speed and buys the one thing a stock system must have: when the shelf and the
 * screen disagree, you can read back every movement and find out why.
 *
 * Nothing here edits or deletes a movement. A mistake is corrected with `reverse()`, which
 * writes an opposite movement pointing at the original, so the history of what was believed
 * and when survives.
 */
final class Stock
{
    /** Movements that add stock. */
    public const IN_KINDS = ['receipt', 'return', 'adjustment-in', 'transfer-in', 'production'];

    /** Movements that remove it. */
    public const OUT_KINDS = ['issue', 'sale', 'adjustment-out', 'transfer-out', 'wastage', 'sample'];

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock = new Clock(),
    ) {
    }

    /**
     * Record a movement.
     *
     * $quantity is always given positive; `$kind` decides the sign. A caller that has to
     * remember to negate is a caller that will one day receive stock as an issue.
     *
     * @param array<string,mixed> $data
     * @return array{0:int|null,1:array<string,string>}
     */
    public function move(array $data): array
    {
        $itemId = (int)($data['item_id'] ?? 0);
        $locationId = (int)($data['location_id'] ?? 0);
        $kind = (string)($data['kind'] ?? '');
        $quantity = (int)($data['quantity'] ?? 0);
        $batchId = isset($data['batch_id']) && (int)$data['batch_id'] > 0 ? (int)$data['batch_id'] : null;

        $errors = [];
        if (!in_array($kind, [...self::IN_KINDS, ...self::OUT_KINDS], true)) {
            $errors['kind'] = 'That is not a movement type.';
        }
        if ($quantity <= 0) {
            // Zero records nothing and a negative here would fight the sign convention.
            $errors['quantity'] = 'Give a quantity greater than zero.';
        }
        $item = $this->db->first('SELECT * FROM inv_items WHERE id = ?', [$itemId]);
        if ($item === null) {
            $errors['item_id'] = 'No such item.';
        }
        if ($this->db->value('SELECT 1 FROM inv_locations WHERE id = ? AND active = 1', [$locationId]) === null) {
            $errors['location_id'] = 'No such active location.';
        }
        if ($item !== null && (int)$item['tracks_batches'] === 1 && $batchId === null) {
            // An item under batch control without a batch cannot be recalled or expiry-checked,
            // which is the only reason to track batches at all.
            $errors['batch_id'] = 'This item is batch-tracked; give a batch.';
        }
        if ($batchId !== null && $this->db->value(
            'SELECT 1 FROM inv_batches WHERE id = ? AND item_id = ?',
            [$batchId, $itemId]
        ) === null) {
            $errors['batch_id'] = 'That batch does not belong to this item.';
        }
        if ($errors !== []) {
            return [null, $errors];
        }

        $signed = in_array($kind, self::OUT_KINDS, true) ? -$quantity : $quantity;

        // The check and the write are one transaction: separately, two issues racing can
        // both see enough stock and both take it, and the balance goes negative.
        return $this->db->transaction(function (Connection $db) use ($data, $itemId, $locationId, $batchId, $kind, $signed, $quantity): array {
            if ($signed < 0 && empty($data['allow_negative'])) {
                $available = $this->onHand($itemId, $locationId, $batchId);
                if ($quantity > $available) {
                    return [null, ['quantity' => sprintf(
                        'Only %d in stock at this location; cannot issue %d.',
                        $available,
                        $quantity
                    )]];
                }
            }

            $id = $db->insert('inv_movements', [
                'item_id'         => $itemId,
                'location_id'     => $locationId,
                'batch_id'        => $batchId,
                'quantity'        => $signed,
                'kind'            => $kind,
                'reference'       => mb_substr(trim((string)($data['reference'] ?? '')), 0, 64),
                'note'            => mb_substr(trim((string)($data['note'] ?? '')), 0, 255),
                'unit_cost_minor' => (int)($data['unit_cost_minor'] ?? 0),
                'user_id'         => isset($data['user_id']) ? (int)$data['user_id'] : null,
                'created_at'      => $this->clock->now(),
            ]);
            $this->refreshCache($db, $itemId, $locationId);

            return [$id, []];
        });
    }

    /**
     * Move stock between locations as two movements, in one transaction.
     *
     * Two movements rather than one row with a from and a to, so each location's balance is
     * still a plain sum over its own rows — a transfer that only exists as a special case has
     * to be handled by every query that counts stock.
     *
     * @param array<string,mixed> $data
     * @return array<string,string> errors; empty on success
     */
    public function transfer(array $data): array
    {
        $from = (int)($data['from_location_id'] ?? 0);
        $to = (int)($data['to_location_id'] ?? 0);
        if ($from === $to) {
            return ['to_location_id' => 'Choose a different destination.'];
        }

        return $this->db->transaction(function () use ($data, $from, $to): array {
            [, $errors] = $this->move([
                'item_id' => $data['item_id'] ?? 0, 'location_id' => $from,
                'batch_id' => $data['batch_id'] ?? null, 'quantity' => $data['quantity'] ?? 0,
                'kind' => 'transfer-out', 'reference' => $data['reference'] ?? '',
                'note' => 'To location ' . $to, 'user_id' => $data['user_id'] ?? null,
            ]);
            if ($errors !== []) {
                return $errors;
            }
            [, $errors] = $this->move([
                'item_id' => $data['item_id'] ?? 0, 'location_id' => $to,
                'batch_id' => $data['batch_id'] ?? null, 'quantity' => $data['quantity'] ?? 0,
                'kind' => 'transfer-in', 'reference' => $data['reference'] ?? '',
                'note' => 'From location ' . $from, 'user_id' => $data['user_id'] ?? null,
            ]);

            return $errors;
        });
    }

    /**
     * Correct a mistaken movement by writing its opposite.
     *
     * The original stays. Editing or deleting it would leave the stock right and the story
     * wrong, and the story is what an audit asks for.
     *
     * @return array{0:int|null,1:array<string,string>}
     */
    public function reverse(int $movementId, string $note = '', ?int $userId = null): array
    {
        $original = $this->db->first('SELECT * FROM inv_movements WHERE id = ?', [$movementId]);
        if ($original === null) {
            return [null, ['id' => 'No such movement.']];
        }
        if ($this->db->value('SELECT 1 FROM inv_movements WHERE reverses_id = ?', [$movementId]) !== null) {
            return [null, ['id' => 'That movement has already been reversed.']];
        }

        $result = $this->db->transaction(function (Connection $db) use ($original, $movementId, $note, $userId): int {
            $id = $db->insert('inv_movements', [
                'item_id'         => (int)$original['item_id'],
                'location_id'     => (int)$original['location_id'],
                'batch_id'        => $original['batch_id'],
                'quantity'        => -(int)$original['quantity'],
                'kind'            => (int)$original['quantity'] < 0 ? 'adjustment-in' : 'adjustment-out',
                'reference'       => (string)$original['reference'],
                'note'            => mb_substr($note !== '' ? $note : 'Reversal of movement ' . $movementId, 0, 255),
                'unit_cost_minor' => (int)$original['unit_cost_minor'],
                'user_id'         => $userId,
                'reverses_id'     => $movementId,
                'created_at'      => $this->clock->now(),
            ]);
            $this->refreshCache($db, (int)$original['item_id'], (int)$original['location_id']);

            return $id;
        });

        return [$result, []];
    }

    /**
     * Stock on hand, summed from the ledger.
     *
     * Not read from the cache: this is the figure everything else checks against, and a
     * cache that can answer this question is a cache that will one day answer it wrongly.
     */
    public function onHand(int $itemId, ?int $locationId = null, ?int $batchId = null): int
    {
        $sql = 'SELECT COALESCE(SUM(quantity), 0) FROM inv_movements WHERE item_id = ?';
        $params = [$itemId];
        if ($locationId !== null) {
            $sql .= ' AND location_id = ?';
            $params[] = $locationId;
        }
        if ($batchId !== null) {
            $sql .= ' AND batch_id = ?';
            $params[] = $batchId;
        }

        return (int)$this->db->value($sql, $params);
    }

    /**
     * On-hand quantity per location for one item.
     *
     * @return array<int,int> location id => quantity
     */
    public function byLocation(int $itemId): array
    {
        $out = [];
        foreach ($this->db->all(
            'SELECT location_id, SUM(quantity) AS q FROM inv_movements WHERE item_id = ? GROUP BY location_id',
            [$itemId]
        ) as $row) {
            $out[(int)$row['location_id']] = (int)$row['q'];
        }

        return $out;
    }

    /**
     * The movement history for an item, newest first.
     *
     * @return list<array<string,mixed>>
     */
    public function history(int $itemId, int $limit = 100): array
    {
        return $this->db->all(
            'SELECT m.*, l.code AS location_code, b.batch_no
             FROM inv_movements m
             JOIN inv_locations l ON l.id = m.location_id
             LEFT JOIN inv_batches b ON b.id = m.batch_id
             WHERE m.item_id = ?
             ORDER BY m.id DESC LIMIT ' . max(1, min(1000, $limit)),
            [$itemId]
        );
    }

    /**
     * Items at or below their reorder level.
     *
     * The query the stores actually run, rather than a list of everything held.
     *
     * @return list<array<string,mixed>>
     */
    public function belowReorderLevel(): array
    {
        return $this->db->all(
            "SELECT i.id, i.sku, i.name, i.unit, i.reorder_level, i.reorder_quantity,
                    COALESCE((SELECT SUM(quantity) FROM inv_movements m WHERE m.item_id = i.id), 0) AS on_hand
             FROM inv_items i
             WHERE i.active = 1 AND i.reorder_level > 0
               AND COALESCE((SELECT SUM(quantity) FROM inv_movements m WHERE m.item_id = i.id), 0) <= i.reorder_level
             ORDER BY i.name"
        );
    }

    /**
     * Batches expiring within a number of days that still have stock.
     *
     * Only batches with stock: a reminder about an empty expired batch is noise, and noise
     * is what makes people stop reading the report.
     *
     * @return list<array<string,mixed>>
     */
    public function expiringBatches(int $withinDays = 90): array
    {
        $cutoff = gmdate('Y-m-d', $this->clock->timestamp() + $withinDays * 86400);

        return $this->db->all(
            'SELECT b.*, i.sku, i.name,
                    COALESCE((SELECT SUM(quantity) FROM inv_movements m WHERE m.batch_id = b.id), 0) AS on_hand
             FROM inv_batches b
             JOIN inv_items i ON i.id = b.item_id
             WHERE b.expires_on IS NOT NULL AND b.expires_on <= ?
               AND COALESCE((SELECT SUM(quantity) FROM inv_movements m WHERE m.batch_id = b.id), 0) > 0
             ORDER BY b.expires_on',
            [$cutoff]
        );
    }

    /**
     * Rebuild the whole cache from the ledger.
     *
     * Safe to run at any time, and the answer to "the cache looks wrong": it is derived, so
     * it can always be thrown away and recomputed.
     */
    public function rebuildCache(): int
    {
        return $this->db->transaction(function (Connection $db): int {
            $db->run('DELETE FROM inv_stock_cache');
            $rows = $db->all(
                'SELECT item_id, location_id, SUM(quantity) AS q FROM inv_movements GROUP BY item_id, location_id'
            );
            foreach ($rows as $row) {
                $db->insert('inv_stock_cache', [
                    'item_id'     => (int)$row['item_id'],
                    'location_id' => (int)$row['location_id'],
                    'quantity'    => (int)$row['q'],
                    'updated_at'  => $this->clock->now(),
                ]);
            }

            return count($rows);
        });
    }

    private function refreshCache(Connection $db, int $itemId, int $locationId): void
    {
        $quantity = (int)$db->value(
            'SELECT COALESCE(SUM(quantity), 0) FROM inv_movements WHERE item_id = ? AND location_id = ?',
            [$itemId, $locationId]
        );
        $existing = $db->first(
            'SELECT id FROM inv_stock_cache WHERE item_id = ? AND location_id = ?',
            [$itemId, $locationId]
        );
        if ($existing !== null) {
            $db->update('inv_stock_cache', [
                'quantity'   => $quantity,
                'updated_at' => $this->clock->now(),
            ], ['id' => (int)$existing['id']]);

            return;
        }
        $db->insert('inv_stock_cache', [
            'item_id'     => $itemId,
            'location_id' => $locationId,
            'quantity'    => $quantity,
            'updated_at'  => $this->clock->now(),
        ]);
    }
}
