<?php

declare(strict_types=1);

namespace Platform\Crm;

use Platform\Core\Database\Connection;
use Platform\Core\Support\Clock;
use Platform\Core\Support\Str;

/**
 * Companies: customers, suppliers and prospects.
 *
 * Archived rather than deleted. A company with enquiries and quotations against it cannot be
 * removed without either orphaning that history or deleting it, and deleting a customer's
 * history to tidy a list is not a trade anyone makes knowingly. `archive()` takes it out of
 * every list; `purge()` exists for a record created in error and says plainly what it takes
 * with it.
 */
final class Companies
{
    public const KINDS = ['customer', 'supplier', 'prospect', 'partner'];

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock = new Clock(),
    ) {
    }

    /**
     * @param array<string,mixed> $data
     * @return array{0:int|null,1:array<string,string>} the new id and any field errors
     */
    public function create(array $data): array
    {
        $errors = $this->validate($data);
        if ($errors !== []) {
            return [null, $errors];
        }

        $name = trim((string)$data['name']);
        $id = $this->db->insert('crm_companies', [
            'name'       => $name,
            'slug'       => $this->uniqueSlug($name),
            'kind'       => in_array($data['kind'] ?? '', self::KINDS, true) ? (string)$data['kind'] : 'customer',
            'tax_id'     => trim((string)($data['tax_id'] ?? '')),
            'website'    => self::safeUrl((string)($data['website'] ?? '')),
            'address'    => trim((string)($data['address'] ?? '')),
            'city'       => trim((string)($data['city'] ?? '')),
            'region'     => trim((string)($data['region'] ?? '')),
            'postcode'   => trim((string)($data['postcode'] ?? '')),
            'country'    => strtoupper(substr(trim((string)($data['country'] ?? '')), 0, 2)),
            'notes'      => trim((string)($data['notes'] ?? '')),
            'owner_id'   => isset($data['owner_id']) ? (int)$data['owner_id'] : null,
            'created_at' => $this->clock->now(),
            'updated_at' => $this->clock->now(),
        ]);

        return [$id, []];
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,string> field errors; empty on success
     */
    public function update(int $id, array $data): array
    {
        $errors = $this->validate($data, $id);
        if ($errors !== []) {
            return $errors;
        }

        $fields = ['name', 'kind', 'tax_id', 'website', 'address', 'city', 'region', 'postcode', 'country', 'notes'];
        $set = ['updated_at' => $this->clock->now()];
        foreach ($fields as $field) {
            if (!array_key_exists($field, $data)) {
                continue;
            }
            $set[$field] = match ($field) {
                'website' => self::safeUrl((string)$data[$field]),
                'country' => strtoupper(substr(trim((string)$data[$field]), 0, 2)),
                'kind'    => in_array($data[$field], self::KINDS, true) ? (string)$data[$field] : 'customer',
                default   => trim((string)$data[$field]),
            };
        }
        if (array_key_exists('owner_id', $data)) {
            $set['owner_id'] = $data['owner_id'] === null ? null : (int)$data['owner_id'];
        }
        $this->db->update('crm_companies', $set, ['id' => $id]);

        return [];
    }

    /** @return array<string,mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->first('SELECT * FROM crm_companies WHERE id = ?', [$id]);
    }

    /** @return array<string,mixed>|null */
    public function findBySlug(string $slug): ?array
    {
        return $this->db->first('SELECT * FROM crm_companies WHERE slug = ?', [$slug]);
    }

    /**
     * Search by name, tax id or city.
     *
     * @return list<array<string,mixed>>
     */
    public function search(string $term = '', string $kind = '', int $limit = 50, int $offset = 0): array
    {
        $where = ['archived = 0'];
        $params = [];
        if ($term !== '') {
            // ESCAPE is explicit because SQLite has no default escape character; the
            // character is '!' rather than a backslash because MySQL treats a backslash as
            // an escape inside the literal itself and rejects the clause. See
            // Str::LIKE_ESCAPE.
            $where[] = "(name LIKE ? ESCAPE '!' OR tax_id LIKE ? ESCAPE '!' OR city LIKE ? ESCAPE '!')";
            // Escaped so a customer named "100% Pure" does not match everything.
            $like = '%' . self::escapeLike($term) . '%';
            array_push($params, $like, $like, $like);
        }
        if (in_array($kind, self::KINDS, true)) {
            $where[] = 'kind = ?';
            $params[] = $kind;
        }

        return $this->db->all(
            'SELECT * FROM crm_companies WHERE ' . implode(' AND ', $where)
            . ' ORDER BY name LIMIT ' . max(1, min(500, $limit)) . ' OFFSET ' . max(0, $offset),
            $params
        );
    }

    public function count(string $kind = ''): int
    {
        if (in_array($kind, self::KINDS, true)) {
            return (int)$this->db->value('SELECT COUNT(*) FROM crm_companies WHERE archived = 0 AND kind = ?', [$kind]);
        }

        return (int)$this->db->value('SELECT COUNT(*) FROM crm_companies WHERE archived = 0');
    }

    /** Take a company out of every list, keeping its history. */
    public function archive(int $id): void
    {
        $this->db->update('crm_companies', ['archived' => 1, 'updated_at' => $this->clock->now()], ['id' => $id]);
    }

    public function restore(int $id): void
    {
        $this->db->update('crm_companies', ['archived' => 0, 'updated_at' => $this->clock->now()], ['id' => $id]);
    }

    /**
     * Delete a company created in error, keeping its enquiries and quotations.
     *
     * Those are detached rather than deleted: the foreign keys are ON DELETE SET NULL, so a
     * quotation that was actually sent to someone survives with its company reference
     * cleared. Removing the record of a document that left the building is not something a
     * "delete the duplicate" action should quietly do.
     */
    public function purge(int $id): void
    {
        $this->db->delete('crm_contacts', ['company_id' => $id]);
        $this->db->delete('crm_companies', ['id' => $id]);
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,string>
     */
    private function validate(array $data, ?int $ignoreId = null): array
    {
        $errors = [];
        if (array_key_exists('name', $data)) {
            $name = trim((string)$data['name']);
            if ($name === '') {
                $errors['name'] = 'A company name is required.';
            } elseif (mb_strlen($name) > 191) {
                $errors['name'] = 'That name is too long.';
            } else {
                $clash = $this->db->first(
                    'SELECT id FROM crm_companies WHERE name = ? AND archived = 0',
                    [$name]
                );
                // A warning, not a hard stop — two real companies can share a name, and
                // refusing the second is worse than a duplicate someone can merge.
                if ($clash !== null && (int)$clash['id'] !== $ignoreId) {
                    $errors['name_duplicate'] = 'A company with this name already exists.';
                }
            }
        } elseif ($ignoreId === null) {
            $errors['name'] = 'A company name is required.';
        }

        return $errors;
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name);
        $slug = $base;
        $n = 2;
        while ($this->db->value('SELECT 1 FROM crm_companies WHERE slug = ?', [$slug]) !== null) {
            $slug = $base . '-' . $n++;
        }

        return $slug;
    }

    /** Keep only http(s) links: a javascript: URL in a profile field becomes a click-through XSS. */
    private static function safeUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }
        if (!preg_match('#^https?://#i', $url)) {
            $url = 'https://' . $url;
        }

        return filter_var($url, FILTER_VALIDATE_URL) ? $url : '';
    }

    /** Kept as a named entry point for callers in this module; the rule lives in the core. */
    public static function escapeLike(string $term): string
    {
        return Str::escapeLike($term);
    }
}
