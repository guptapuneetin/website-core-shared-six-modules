<?php

declare(strict_types=1);

namespace Platform\Crm;

use Platform\Core\Database\Connection;
use Platform\Core\Support\Clock;
use Platform\Core\Support\Str;

/**
 * Enquiries and the pipeline they move through.
 *
 * Stages are a fixed list, not free text: a pipeline whose stage names are typed per record
 * cannot be counted, and "Quoted"/"quoted"/"Quote sent" become three columns on the board.
 * `STAGES` is the list; `move()` refuses anything outside it.
 *
 * Won and lost are terminal. Reopening is deliberate (`reopen()`) rather than a side effect
 * of moving the stage back, so a closed figure in a report cannot quietly change.
 */
final class Enquiries
{
    public const STAGES = ['new', 'qualifying', 'quoted', 'negotiating', 'won', 'lost'];
    public const OPEN_STAGES = ['new', 'qualifying', 'quoted', 'negotiating'];
    public const CLOSED_STAGES = ['won', 'lost'];

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock = new Clock(),
    ) {
    }

    /**
     * @param array<string,mixed> $data
     * @param list<array<string,mixed>> $items
     * @return array{0:int|null,1:array<string,string>}
     */
    public function create(array $data, array $items = []): array
    {
        $errors = [];
        $subject = trim((string)($data['subject'] ?? ''));
        $body = trim((string)($data['body'] ?? ''));

        if ($subject === '' && $body === '') {
            $errors['subject'] = 'Say what the enquiry is about.';
        }
        if (empty($data['contact_id']) && empty($data['company_id'])) {
            // Without one of them there is nobody to reply to.
            $errors['contact_id'] = 'An enquiry needs a contact or a company.';
        }
        if ($errors !== []) {
            return [null, $errors];
        }

        // The whole enquiry — header and lines — is one transaction. A half-written enquiry
        // with no lines looks answered when it is not.
        $id = $this->db->transaction(function (Connection $db) use ($data, $items, $subject, $body): int {
            $id = $db->insert('crm_enquiries', [
                'reference'   => $this->nextReference(),
                'contact_id'  => isset($data['contact_id']) ? (int)$data['contact_id'] : null,
                'company_id'  => isset($data['company_id']) ? (int)$data['company_id'] : null,
                'subject'     => $subject !== '' ? mb_substr($subject, 0, 255) : Str::excerpt($body, 80),
                'body'        => $body,
                'source'      => mb_substr(trim((string)($data['source'] ?? 'website')), 0, 64),
                'stage'       => 'new',
                'owner_id'    => isset($data['owner_id']) ? (int)$data['owner_id'] : null,
                'value_minor' => (int)($data['value_minor'] ?? 0),
                'currency'    => strtoupper((string)($data['currency'] ?? 'INR')),
                'due_at'      => self::date($data['due_at'] ?? null),
                'created_at'  => $this->clock->now(),
                'updated_at'  => $this->clock->now(),
            ]);

            foreach ($items as $item) {
                $description = trim((string)($item['description'] ?? ''));
                $code = trim((string)($item['item_code'] ?? ''));
                if ($description === '' && $code === '') {
                    continue;
                }
                $db->insert('crm_enquiry_items', [
                    'enquiry_id'  => $id,
                    'item_code'   => mb_substr($code, 0, 64),
                    'description' => mb_substr($description, 0, 255),
                    'quantity'    => max(1, (int)($item['quantity'] ?? 1)),
                    'unit'        => mb_substr(trim((string)($item['unit'] ?? '')), 0, 32),
                    'note'        => mb_substr(trim((string)($item['note'] ?? '')), 0, 255),
                ]);
            }

            return $id;
        });

        return [$id, []];
    }

    /** @return array<string,mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->first('SELECT * FROM crm_enquiries WHERE id = ?', [$id]);
    }

    /** @return array<string,mixed>|null */
    public function findByReference(string $reference): ?array
    {
        return $this->db->first('SELECT * FROM crm_enquiries WHERE reference = ?', [strtoupper(trim($reference))]);
    }

    /** @return list<array<string,mixed>> */
    public function items(int $enquiryId): array
    {
        return $this->db->all('SELECT * FROM crm_enquiry_items WHERE enquiry_id = ? ORDER BY id', [$enquiryId]);
    }

    /**
     * Move an enquiry to another stage.
     *
     * @return array<string,string> errors; empty on success
     */
    public function move(int $id, string $stage, string $reason = ''): array
    {
        if (!in_array($stage, self::STAGES, true)) {
            return ['stage' => 'That is not a pipeline stage.'];
        }
        $enquiry = $this->find($id);
        if ($enquiry === null) {
            return ['id' => 'No such enquiry.'];
        }
        if (in_array((string)$enquiry['stage'], self::CLOSED_STAGES, true)) {
            // Reopening is its own deliberate action, so a won or lost figure in a report
            // cannot change as a side effect of someone dragging a card.
            return ['stage' => 'This enquiry is closed. Reopen it first.'];
        }
        if ($stage === 'lost' && trim($reason) === '') {
            // A lost enquiry with no reason teaches nothing, and the reason is never
            // recovered later.
            return ['closed_reason' => 'Say why it was lost.'];
        }

        $closing = in_array($stage, self::CLOSED_STAGES, true);
        $this->db->update('crm_enquiries', [
            'stage'         => $stage,
            'closed_at'     => $closing ? $this->clock->now() : null,
            'closed_reason' => $closing ? mb_substr(trim($reason), 0, 191) : '',
            'updated_at'    => $this->clock->now(),
        ], ['id' => $id]);

        return [];
    }

    public function reopen(int $id, string $stage = 'negotiating'): array
    {
        if (!in_array($stage, self::OPEN_STAGES, true)) {
            return ['stage' => 'Reopen into an open stage.'];
        }
        $this->db->update('crm_enquiries', [
            'stage'         => $stage,
            'closed_at'     => null,
            'closed_reason' => '',
            'updated_at'    => $this->clock->now(),
        ], ['id' => $id]);

        return [];
    }

    public function assign(int $id, ?int $ownerId): void
    {
        $this->db->update('crm_enquiries', [
            'owner_id'   => $ownerId,
            'updated_at' => $this->clock->now(),
        ], ['id' => $id]);
    }

    /**
     * The pipeline, grouped by stage, newest first within each.
     *
     * @return array<string,list<array<string,mixed>>> every open stage is present, even when empty
     */
    public function board(?int $ownerId = null, int $perStage = 50): array
    {
        $board = array_fill_keys(self::OPEN_STAGES, []);
        $params = [];
        $where = "e.stage IN ('" . implode("','", self::OPEN_STAGES) . "')";
        if ($ownerId !== null) {
            $where .= ' AND e.owner_id = ?';
            $params[] = $ownerId;
        }

        $rows = $this->db->all(
            "SELECT e.*, c.name AS contact_name, co.name AS company_name
             FROM crm_enquiries e
             LEFT JOIN crm_contacts c ON c.id = e.contact_id
             LEFT JOIN crm_companies co ON co.id = e.company_id
             WHERE {$where}
             ORDER BY e.created_at DESC",
            $params
        );

        foreach ($rows as $row) {
            $stage = (string)$row['stage'];
            if (count($board[$stage]) < $perStage) {
                $board[$stage][] = $row;
            }
        }

        return $board;
    }

    /**
     * Counts and total value by stage.
     *
     * Open stages are reported even when they hold nothing: a stage missing from a summary
     * reads as "not measured", while a zero reads as "nothing there", and those are
     * different answers.
     *
     * @return array<string,array{count:int,value_minor:int}>
     */
    public function summary(): array
    {
        $summary = [];
        foreach (self::STAGES as $stage) {
            $summary[$stage] = ['count' => 0, 'value_minor' => 0];
        }
        foreach ($this->db->all(
            'SELECT stage, COUNT(*) AS n, SUM(value_minor) AS v FROM crm_enquiries GROUP BY stage'
        ) as $row) {
            $stage = (string)$row['stage'];
            if (isset($summary[$stage])) {
                $summary[$stage] = ['count' => (int)$row['n'], 'value_minor' => (int)$row['v']];
            }
        }

        return $summary;
    }

    /**
     * Open enquiries nobody has touched for a while, oldest first.
     *
     * This is the query the business actually needs: not "how many enquiries do we have" but
     * "which ones are going quiet".
     *
     * @return list<array<string,mixed>>
     */
    public function stale(int $days = 7, int $limit = 50): array
    {
        return $this->db->all(
            "SELECT e.*, c.name AS contact_name, c.email AS contact_email, co.name AS company_name
             FROM crm_enquiries e
             LEFT JOIN crm_contacts c ON c.id = e.contact_id
             LEFT JOIN crm_companies co ON co.id = e.company_id
             WHERE e.stage IN ('" . implode("','", self::OPEN_STAGES) . "')
               AND e.updated_at < ?
             ORDER BY e.updated_at LIMIT " . max(1, min(500, $limit)),
            [$this->clock->now(-$days * 86400)]
        );
    }

    /** @return list<array<string,mixed>> */
    public function forContact(int $contactId): array
    {
        return $this->db->all(
            'SELECT * FROM crm_enquiries WHERE contact_id = ? ORDER BY id DESC',
            [$contactId]
        );
    }

    /** @return list<array<string,mixed>> */
    public function forCompany(int $companyId): array
    {
        return $this->db->all(
            'SELECT * FROM crm_enquiries WHERE company_id = ? ORDER BY id DESC',
            [$companyId]
        );
    }

    /**
     * A reference people can read out over the phone: ENQ-2026-0001.
     *
     * Sequential within the year, derived from the highest existing reference rather than a
     * row count, so deleting a record cannot cause the next one to reuse its number.
     */
    private function nextReference(): string
    {
        $year = substr($this->clock->today(), 0, 4);
        $last = (string)$this->db->value(
            "SELECT reference FROM crm_enquiries WHERE reference LIKE ? ESCAPE '\\'
             ORDER BY reference DESC LIMIT 1",
            ["ENQ-{$year}-%"]
        );
        $n = $last !== '' ? (int)substr($last, -4) + 1 : 1;

        return sprintf('ENQ-%s-%04d', $year, $n);
    }

    private static function date(mixed $value): ?string
    {
        $value = trim((string)($value ?? ''));

        return preg_match('/^\d{4}-\d{2}-\d{2}/', $value) ? substr($value, 0, 10) : null;
    }
}
