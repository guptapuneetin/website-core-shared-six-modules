<?php

declare(strict_types=1);

namespace Platform\Inventory;

use Platform\Core\Database\Connection;
use Platform\Core\Support\Clock;
use Platform\Core\Support\Str;

/**
 * The item register, and the one place that decides what the outside world may see.
 *
 * The internal/external split is `visibility` on one row rather than two sets of tables,
 * because the same physical item is both a stores record and a catalogue entry and keeping
 * two copies is how the two drift apart.
 *
 * What `publicCatalogue()` returns is the whole contract with the outside: it selects named
 * columns, never `SELECT *`. A later migration adding a cost or supplier column would
 * otherwise start publishing it, and nobody would notice until a customer did.
 */
final class Items
{
    public const VISIBILITIES = ['internal', 'public'];

    /** Columns the public catalogue may expose. Cost and supplier columns are not here. */
    private const PUBLIC_COLUMNS = 'id, sku, name, slug, category, description, unit, pack_size,
                                    storage, hazard_class, list_price_minor, currency, price_on_request';

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock = new Clock(),
    ) {
    }

    /**
     * @param array<string,mixed> $data
     * @return array{0:int|null,1:array<string,string>}
     */
    public function create(array $data): array
    {
        $errors = [];
        $sku = strtoupper(trim((string)($data['sku'] ?? '')));
        $name = trim((string)($data['name'] ?? ''));

        if ($sku === '') {
            $errors['sku'] = 'An item code is required.';
        } elseif ($this->findBySku($sku) !== null) {
            // The SKU is what a purchase order and a goods-in note are matched on; two items
            // sharing one means stock is booked against the wrong thing.
            $errors['sku'] = 'That item code is already in use.';
        }
        if ($name === '') {
            $errors['name'] = 'A name is required.';
        }
        if (isset($data['visibility']) && !in_array($data['visibility'], self::VISIBILITIES, true)) {
            $errors['visibility'] = 'Visibility is either internal or public.';
        }
        if ($errors !== []) {
            return [null, $errors];
        }

        $id = $this->db->insert('inv_items', [
            'sku'              => $sku,
            'name'             => $name,
            'slug'             => $this->uniqueSlug($name),
            'category'         => trim((string)($data['category'] ?? '')),
            'description'      => trim((string)($data['description'] ?? '')),
            'unit'             => trim((string)($data['unit'] ?? 'each')),
            'pack_size'        => trim((string)($data['pack_size'] ?? '')),
            'hazard_class'     => trim((string)($data['hazard_class'] ?? '')),
            'storage'          => trim((string)($data['storage'] ?? '')),
            'reorder_level'    => max(0, (int)($data['reorder_level'] ?? 0)),
            'reorder_quantity' => max(0, (int)($data['reorder_quantity'] ?? 0)),
            'tracks_batches'   => !empty($data['tracks_batches']) ? 1 : 0,
            // Internal by default. Anything that has to be opted into cannot be published by
            // forgetting a field.
            'visibility'       => (string)($data['visibility'] ?? 'internal'),
            'list_price_minor' => max(0, (int)($data['list_price_minor'] ?? 0)),
            'currency'         => strtoupper((string)($data['currency'] ?? 'INR')),
            'price_on_request' => !empty($data['price_on_request']) ? 1 : 0,
            'created_at'       => $this->clock->now(),
            'updated_at'       => $this->clock->now(),
        ]);

        return [$id, []];
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,string> errors; empty on success
     */
    public function update(int $id, array $data): array
    {
        if ($this->find($id) === null) {
            return ['id' => 'No such item.'];
        }
        if (isset($data['visibility']) && !in_array($data['visibility'], self::VISIBILITIES, true)) {
            return ['visibility' => 'Visibility is either internal or public.'];
        }

        $allowed = ['name', 'category', 'description', 'unit', 'pack_size', 'hazard_class', 'storage',
                    'reorder_level', 'reorder_quantity', 'visibility', 'list_price_minor', 'currency'];
        $set = ['updated_at' => $this->clock->now()];
        foreach ($allowed as $field) {
            if (!array_key_exists($field, $data)) {
                continue;
            }
            $set[$field] = match ($field) {
                'reorder_level', 'reorder_quantity', 'list_price_minor' => max(0, (int)$data[$field]),
                'currency' => strtoupper((string)$data[$field]),
                default    => trim((string)$data[$field]),
            };
        }
        foreach (['tracks_batches', 'price_on_request', 'active'] as $flag) {
            if (array_key_exists($flag, $data)) {
                $set[$flag] = !empty($data[$flag]) ? 1 : 0;
            }
        }
        $this->db->update('inv_items', $set, ['id' => $id]);

        return [];
    }

    /** @return array<string,mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->first('SELECT * FROM inv_items WHERE id = ?', [$id]);
    }

    /** @return array<string,mixed>|null */
    public function findBySku(string $sku): ?array
    {
        return $this->db->first('SELECT * FROM inv_items WHERE sku = ?', [strtoupper(trim($sku))]);
    }

    /**
     * The internal register: everything, including items not shown publicly.
     *
     * @return list<array<string,mixed>>
     */
    public function search(string $term = '', string $category = '', int $limit = 100): array
    {
        $where = ['active = 1'];
        $params = [];
        if ($term !== '') {
            $where[] = "(name LIKE ? ESCAPE '!' OR sku LIKE ? ESCAPE '!')";
            $like = '%' . self::escapeLike($term) . '%';
            array_push($params, $like, $like);
        }
        if ($category !== '') {
            $where[] = 'category = ?';
            $params[] = $category;
        }

        return $this->db->all(
            'SELECT * FROM inv_items WHERE ' . implode(' AND ', $where)
            . ' ORDER BY name LIMIT ' . max(1, min(500, $limit)),
            $params
        );
    }

    /**
     * The external catalogue: public, active items only, named columns only.
     *
     * Named columns rather than `SELECT *` on purpose. A later migration adding a cost,
     * margin or supplier column would otherwise start publishing it, and the first person to
     * notice would be a customer.
     *
     * @return list<array<string,mixed>>
     */
    public function publicCatalogue(string $term = '', string $category = '', int $limit = 100, int $offset = 0): array
    {
        $where = ["visibility = 'public'", 'active = 1'];
        $params = [];
        if ($term !== '') {
            $where[] = "(name LIKE ? ESCAPE '!' OR sku LIKE ? ESCAPE '!' OR category LIKE ? ESCAPE '!')";
            $like = '%' . self::escapeLike($term) . '%';
            array_push($params, $like, $like, $like);
        }
        if ($category !== '') {
            $where[] = 'category = ?';
            $params[] = $category;
        }

        return $this->db->all(
            'SELECT ' . self::PUBLIC_COLUMNS . ' FROM inv_items WHERE ' . implode(' AND ', $where)
            . ' ORDER BY name LIMIT ' . max(1, min(200, $limit)) . ' OFFSET ' . max(0, $offset),
            $params
        );
    }

    /** One public item by slug, or null when it is internal, inactive or unknown. */
    public function publicItem(string $slug): ?array
    {
        return $this->db->first(
            'SELECT ' . self::PUBLIC_COLUMNS . " FROM inv_items
             WHERE slug = ? AND visibility = 'public' AND active = 1",
            [trim($slug)]
        );
    }

    /**
     * What the catalogue says about availability.
     *
     * Deliberately a band, not a number. Publishing an exact count tells competitors the
     * size of the business and turns every stock correction into a visible change; it also
     * promises a precision that a shelf count cannot keep. "In stock" is what a buyer needs.
     */
    public function availabilityLabel(int $itemId, Stock $stock): string
    {
        $onHand = $stock->onHand($itemId);
        if ($onHand <= 0) {
            return 'made-to-order';
        }

        return $onHand < 5 ? 'low-stock' : 'in-stock';
    }

    /** @return list<string> */
    public function categories(bool $publicOnly = false): array
    {
        $sql = "SELECT DISTINCT category FROM inv_items WHERE active = 1 AND category <> ''";
        if ($publicOnly) {
            $sql .= " AND visibility = 'public'";
        }

        return array_map(
            static fn(array $row): string => (string)$row['category'],
            $this->db->all($sql . ' ORDER BY category')
        );
    }

    public function addBatch(int $itemId, string $batchNo, ?string $expiresOn = null, string $note = ''): ?int
    {
        $batchNo = trim($batchNo);
        if ($batchNo === '' || $this->find($itemId) === null) {
            return null;
        }
        if ($this->db->value('SELECT 1 FROM inv_batches WHERE item_id = ? AND batch_no = ?', [$itemId, $batchNo]) !== null) {
            return null;
        }

        return $this->db->insert('inv_batches', [
            'item_id'     => $itemId,
            'batch_no'    => $batchNo,
            'expires_on'  => $expiresOn !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $expiresOn) ? $expiresOn : null,
            'received_on' => $this->clock->today(),
            'note'        => mb_substr(trim($note), 0, 255),
        ]);
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name);
        $slug = $base;
        $n = 2;
        while ($this->db->value('SELECT 1 FROM inv_items WHERE slug = ?', [$slug]) !== null) {
            $slug = $base . '-' . $n++;
        }

        return $slug;
    }

    /** Kept as a named entry point for callers in this module; the rule lives in the core. */
    public static function escapeLike(string $term): string
    {
        return Str::escapeLike($term);
    }
}
