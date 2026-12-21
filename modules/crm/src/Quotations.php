<?php

declare(strict_types=1);

namespace Platform\Crm;

use Platform\Core\Database\Connection;
use Platform\Core\Support\Clock;

/**
 * Quotations: priced lines, totals, and the states a quotation moves through.
 *
 * The rule the rest of this class exists to enforce: **an issued quotation is not edited.**
 * A quotation that has gone to a customer is a document they hold a copy of, and silently
 * changing the one in the database means the two no longer agree — which is discovered at
 * the worst possible moment, when someone disputes a price. Changing an issued quotation
 * means issuing a revision (`revise()`), which supersedes the original and keeps both.
 *
 * Totals are always recomputed from the lines, never taken from input. A total that can be
 * posted independently of its lines is a total that will one day disagree with them.
 */
final class Quotations
{
    public const STATUSES = ['draft', 'issued', 'accepted', 'declined', 'expired', 'superseded'];

    /** Statuses in which the customer has seen the document and it must not change. */
    public const LOCKED_STATUSES = ['issued', 'accepted', 'declined', 'expired', 'superseded'];

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock = new Clock(),
    ) {
    }

    /**
     * Start a draft quotation, optionally from an enquiry.
     *
     * @param array<string,mixed> $data
     * @param list<array<string,mixed>> $items
     * @return array{0:int|null,1:array<string,string>}
     */
    public function create(array $data, array $items = []): array
    {
        if (empty($data['company_id']) && empty($data['contact_id'])) {
            return [null, ['contact_id' => 'A quotation needs a company or a contact.']];
        }

        $id = $this->db->transaction(function (Connection $db) use ($data, $items): int {
            $id = $db->insert('crm_quotations', [
                'reference'   => $this->nextReference(),
                'enquiry_id'  => isset($data['enquiry_id']) ? (int)$data['enquiry_id'] : null,
                'company_id'  => isset($data['company_id']) ? (int)$data['company_id'] : null,
                'contact_id'  => isset($data['contact_id']) ? (int)$data['contact_id'] : null,
                'status'      => 'draft',
                'currency'    => strtoupper((string)($data['currency'] ?? 'INR')),
                'valid_until' => self::date($data['valid_until'] ?? null),
                'terms'       => trim((string)($data['terms'] ?? '')),
                'owner_id'    => isset($data['owner_id']) ? (int)$data['owner_id'] : null,
                'created_at'  => $this->clock->now(),
                'updated_at'  => $this->clock->now(),
            ]);
            $this->writeItems($db, $id, $items);
            $this->recalculate($db, $id);

            return $id;
        });

        return [$id, []];
    }

    /**
     * Replace a draft's lines.
     *
     * @param list<array<string,mixed>> $items
     * @return array<string,string> errors; empty on success
     */
    public function setItems(int $id, array $items): array
    {
        $quotation = $this->find($id);
        if ($quotation === null) {
            return ['id' => 'No such quotation.'];
        }
        if ($this->isLocked($quotation)) {
            return ['status' => 'This quotation has been issued. Create a revision instead of editing it.'];
        }

        $this->db->transaction(function (Connection $db) use ($id, $items): void {
            $db->delete('crm_quotation_items', ['quotation_id' => $id]);
            $this->writeItems($db, $id, $items);
            $this->recalculate($db, $id);
        });

        return [];
    }

    /**
     * Issue a quotation: freeze it and record when it went out.
     *
     * @return array<string,string> errors; empty on success
     */
    public function issue(int $id): array
    {
        $quotation = $this->find($id);
        if ($quotation === null) {
            return ['id' => 'No such quotation.'];
        }
        if ((string)$quotation['status'] !== 'draft') {
            return ['status' => 'Only a draft can be issued.'];
        }
        if ($this->itemCount($id) === 0) {
            // An empty quotation is never what anyone meant to send.
            return ['items' => 'Add at least one line before issuing.'];
        }
        if ((int)$quotation['total_minor'] <= 0) {
            // A zero total is either an unpriced draft or a mistake; both want a second look
            // before the customer sees it.
            return ['items' => 'The total is zero. Price the lines before issuing.'];
        }

        $this->db->update('crm_quotations', [
            'status'     => 'issued',
            'issued_at'  => $this->clock->now(),
            'updated_at' => $this->clock->now(),
        ], ['id' => $id]);

        return [];
    }

    /**
     * Record the customer's answer.
     *
     * @return array<string,string> errors; empty on success
     */
    public function decide(int $id, string $outcome): array
    {
        if (!in_array($outcome, ['accepted', 'declined'], true)) {
            return ['status' => 'An outcome is either accepted or declined.'];
        }
        $quotation = $this->find($id);
        if ($quotation === null) {
            return ['id' => 'No such quotation.'];
        }
        if ((string)$quotation['status'] !== 'issued') {
            return ['status' => 'Only an issued quotation can be accepted or declined.'];
        }

        $this->db->update('crm_quotations', [
            'status'     => $outcome,
            'decided_at' => $this->clock->now(),
            'updated_at' => $this->clock->now(),
        ], ['id' => $id]);

        return [];
    }

    /**
     * Supersede an issued quotation with a new draft carrying its lines.
     *
     * Both survive: the original keeps the figures the customer was actually sent, and the
     * revision is a separate document with its own reference. This is the only sanctioned way
     * to change a price after issuing.
     *
     * @return array{0:int|null,1:array<string,string>}
     */
    public function revise(int $id): array
    {
        $original = $this->find($id);
        if ($original === null) {
            return [null, ['id' => 'No such quotation.']];
        }
        if ((string)$original['status'] === 'draft') {
            return [null, ['status' => 'This is still a draft — edit it directly.']];
        }

        $items = $this->items($id);
        $newId = $this->db->transaction(function (Connection $db) use ($original, $items, $id): int {
            $newId = $db->insert('crm_quotations', [
                'reference'   => $this->nextReference(),
                'enquiry_id'  => $original['enquiry_id'],
                'company_id'  => $original['company_id'],
                'contact_id'  => $original['contact_id'],
                'status'      => 'draft',
                'currency'    => $original['currency'],
                'valid_until' => $original['valid_until'],
                'terms'       => $original['terms'],
                'owner_id'    => $original['owner_id'],
                'created_at'  => $this->clock->now(),
                'updated_at'  => $this->clock->now(),
            ]);
            $this->writeItems($db, $newId, $items);
            $this->recalculate($db, $newId);
            $db->update('crm_quotations', [
                'status'     => 'superseded',
                'updated_at' => $this->clock->now(),
            ], ['id' => $id]);

            return $newId;
        });

        return [$newId, []];
    }

    /**
     * Mark issued quotations past their validity date as expired.
     *
     * Run from a scheduled task. A quotation that is silently still "issued" months later
     * inflates the pipeline and invites someone to honour a stale price.
     */
    public function expireOverdue(): int
    {
        return $this->db->run(
            "UPDATE crm_quotations SET status = 'expired', updated_at = ?
             WHERE status = 'issued' AND valid_until IS NOT NULL AND valid_until < ?",
            [$this->clock->now(), $this->clock->today()]
        )->rowCount();
    }

    /** @return array<string,mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->first('SELECT * FROM crm_quotations WHERE id = ?', [$id]);
    }

    /** @return array<string,mixed>|null */
    public function findByReference(string $reference): ?array
    {
        return $this->db->first('SELECT * FROM crm_quotations WHERE reference = ?', [strtoupper(trim($reference))]);
    }

    /** @return list<array<string,mixed>> */
    public function items(int $quotationId): array
    {
        return $this->db->all(
            'SELECT * FROM crm_quotation_items WHERE quotation_id = ? ORDER BY position, id',
            [$quotationId]
        );
    }

    public function itemCount(int $quotationId): int
    {
        return (int)$this->db->value(
            'SELECT COUNT(*) FROM crm_quotation_items WHERE quotation_id = ?',
            [$quotationId]
        );
    }

    /** @return list<array<string,mixed>> */
    public function forCompany(int $companyId): array
    {
        return $this->db->all('SELECT * FROM crm_quotations WHERE company_id = ? ORDER BY id DESC', [$companyId]);
    }

    /** @param array<string,mixed> $quotation */
    public function isLocked(array $quotation): bool
    {
        return in_array((string)$quotation['status'], self::LOCKED_STATUSES, true);
    }

    public function total(int $id): Money
    {
        $row = $this->find($id);

        return Money::minor((int)($row['total_minor'] ?? 0), (string)($row['currency'] ?? 'INR'));
    }

    /** @param list<array<string,mixed>> $items */
    private function writeItems(Connection $db, int $quotationId, array $items): void
    {
        $position = 0;
        foreach ($items as $item) {
            $description = trim((string)($item['description'] ?? ''));
            $code = trim((string)($item['item_code'] ?? ''));
            if ($description === '' && $code === '') {
                continue;
            }
            $quantity = max(1, (int)($item['quantity'] ?? 1));
            $unitPrice = (int)($item['unit_price_minor'] ?? 0);
            $db->insert('crm_quotation_items', [
                'quotation_id'     => $quotationId,
                'position'         => $position++,
                'item_code'        => mb_substr($code, 0, 64),
                'description'      => mb_substr($description, 0, 255),
                'quantity'         => $quantity,
                'unit'             => mb_substr(trim((string)($item['unit'] ?? '')), 0, 32),
                'unit_price_minor' => $unitPrice,
                'tax_rate_bp'      => max(0, (int)($item['tax_rate_bp'] ?? 0)),
                // Stored rather than computed on read, so a historical line keeps the figure
                // it was quoted at even if the arithmetic here ever changes.
                'line_total_minor' => $unitPrice * $quantity,
            ]);
        }
    }

    /**
     * Recompute the totals from the lines.
     *
     * Tax is worked out per line and summed, not applied to the subtotal: lines can carry
     * different rates, and rounding each line the way it is printed is what makes the
     * document's own arithmetic add up when a customer checks it.
     */
    private function recalculate(Connection $db, int $quotationId): void
    {
        $subtotal = 0;
        $tax = 0;
        foreach ($db->all('SELECT * FROM crm_quotation_items WHERE quotation_id = ?', [$quotationId]) as $item) {
            $line = (int)$item['line_total_minor'];
            $subtotal += $line;
            $tax += (int)round($line * (int)$item['tax_rate_bp'] / 10000);
        }
        $db->update('crm_quotations', [
            'subtotal_minor' => $subtotal,
            'tax_minor'      => $tax,
            'total_minor'    => $subtotal + $tax,
            'updated_at'     => $this->clock->now(),
        ], ['id' => $quotationId]);
    }

    private function nextReference(): string
    {
        $year = substr($this->clock->today(), 0, 4);
        $last = (string)$this->db->value(
            "SELECT reference FROM crm_quotations WHERE reference LIKE ? ESCAPE '\\'
             ORDER BY reference DESC LIMIT 1",
            ["QTN-{$year}-%"]
        );
        $n = $last !== '' ? (int)substr($last, -4) + 1 : 1;

        return sprintf('QTN-%s-%04d', $year, $n);
    }

    private static function date(mixed $value): ?string
    {
        $value = trim((string)($value ?? ''));

        return preg_match('/^\d{4}-\d{2}-\d{2}/', $value) ? substr($value, 0, 10) : null;
    }
}
