<?php

declare(strict_types=1);

namespace Platform\Crm;

use Platform\Core\Auth\Auth;
use Platform\Core\Database\Connection;
use Platform\Core\Support\Clock;

/**
 * The people at a company.
 *
 * A contact may be linked to a platform user account (`user_id`) but does not need one: most
 * people who send an enquiry never register, and requiring an account to be recorded as a
 * contact would mean either turning enquiries away or inventing accounts nobody asked for.
 * When someone does register with an address already on file, `linkUser()` joins the two
 * rather than creating a second contact.
 */
final class Contacts
{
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
        $name = trim((string)($data['name'] ?? ''));
        $email = Auth::normaliseEmail((string)($data['email'] ?? ''));

        if ($name === '') {
            $errors['name'] = 'A name is required.';
        }
        if ($email !== '' && !Auth::isEmail($email)) {
            $errors['email'] = 'That does not look like an e-mail address.';
        }
        if ($email === '' && trim((string)($data['phone'] ?? '')) === '') {
            // Without one or the other the record cannot be acted on, which is the only
            // reason to keep it.
            $errors['email'] = 'Give either an e-mail address or a phone number.';
        }
        if ($errors !== []) {
            return [null, $errors];
        }

        $companyId = isset($data['company_id']) && (int)$data['company_id'] > 0 ? (int)$data['company_id'] : null;
        $id = $this->db->insert('crm_contacts', [
            'company_id' => $companyId,
            'user_id'    => isset($data['user_id']) ? (int)$data['user_id'] : null,
            'name'       => $name,
            'email'      => $email,
            'phone'      => trim((string)($data['phone'] ?? '')),
            'job_title'  => trim((string)($data['job_title'] ?? '')),
            'notes'      => trim((string)($data['notes'] ?? '')),
            'created_at' => $this->clock->now(),
            'updated_at' => $this->clock->now(),
        ]);

        if (!empty($data['is_primary']) && $companyId !== null) {
            $this->makePrimary($id);
        }

        return [$id, []];
    }

    /** @return array<string,mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->first('SELECT * FROM crm_contacts WHERE id = ?', [$id]);
    }

    /** @return array<string,mixed>|null */
    public function findByEmail(string $email, ?int $companyId = null): ?array
    {
        $email = Auth::normaliseEmail($email);
        if ($email === '') {
            return null;
        }
        if ($companyId !== null) {
            return $this->db->first(
                'SELECT * FROM crm_contacts WHERE email = ? AND company_id = ? ORDER BY id LIMIT 1',
                [$email, $companyId]
            );
        }

        return $this->db->first('SELECT * FROM crm_contacts WHERE email = ? ORDER BY id LIMIT 1', [$email]);
    }

    /**
     * Find an existing contact for this address or create one.
     *
     * This is what a public enquiry form calls. The alternative — a new contact row per
     * enquiry — turns a customer's history into a dozen near-identical records nobody can
     * see the pattern in.
     *
     * @param array<string,mixed> $data
     * @return array{0:int|null,1:array<string,string>}
     */
    public function findOrCreate(array $data): array
    {
        $existing = $this->findByEmail((string)($data['email'] ?? ''));
        if ($existing !== null) {
            // A returning customer may have changed job or added a phone number. Fill blanks;
            // never overwrite what is already recorded with something from a web form.
            $fill = [];
            foreach (['phone', 'job_title'] as $field) {
                $value = trim((string)($data[$field] ?? ''));
                if ($value !== '' && (string)$existing[$field] === '') {
                    $fill[$field] = $value;
                }
            }
            if ($fill !== []) {
                $fill['updated_at'] = $this->clock->now();
                $this->db->update('crm_contacts', $fill, ['id' => (int)$existing['id']]);
            }

            return [(int)$existing['id'], []];
        }

        return $this->create($data);
    }

    /** @return list<array<string,mixed>> */
    public function forCompany(int $companyId): array
    {
        return $this->db->all(
            'SELECT * FROM crm_contacts WHERE company_id = ? AND archived = 0 ORDER BY is_primary DESC, name',
            [$companyId]
        );
    }

    /** @return list<array<string,mixed>> */
    public function search(string $term, int $limit = 50): array
    {
        $like = '%' . Companies::escapeLike($term) . '%';

        return $this->db->all(
            "SELECT c.*, co.name AS company_name
             FROM crm_contacts c
             LEFT JOIN crm_companies co ON co.id = c.company_id
             WHERE c.archived = 0
               AND (c.name LIKE ? ESCAPE '\\' OR c.email LIKE ? ESCAPE '\\' OR c.phone LIKE ? ESCAPE '\\')
             ORDER BY c.name LIMIT " . max(1, min(500, $limit)),
            [$like, $like, $like]
        );
    }

    /** Exactly one primary contact per company. */
    public function makePrimary(int $id): void
    {
        $contact = $this->find($id);
        if ($contact === null || $contact['company_id'] === null) {
            return;
        }
        $this->db->transaction(function (Connection $db) use ($contact, $id): void {
            $db->update('crm_contacts', ['is_primary' => 0], ['company_id' => (int)$contact['company_id']]);
            $db->update('crm_contacts', ['is_primary' => 1, 'updated_at' => $this->clock->now()], ['id' => $id]);
        });
    }

    /** Join a contact to a platform user account, when someone registers with a known address. */
    public function linkUser(int $contactId, int $userId): void
    {
        $this->db->update('crm_contacts', [
            'user_id'    => $userId,
            'updated_at' => $this->clock->now(),
        ], ['id' => $contactId]);
    }

    /**
     * Record that this person does not want marketing e-mail.
     *
     * Kept as a timestamp on the contact rather than by deleting the row, because a deleted
     * contact is re-added by the next import and starts receiving mail again. An
     * unsubscribe has to survive the next import to mean anything.
     */
    public function unsubscribe(int $id): void
    {
        $this->db->update('crm_contacts', [
            'unsubscribed_at' => $this->clock->now(),
            'updated_at'      => $this->clock->now(),
        ], ['id' => $id]);
    }

    public function resubscribe(int $id): void
    {
        $this->db->update('crm_contacts', [
            'unsubscribed_at' => null,
            'updated_at'      => $this->clock->now(),
        ], ['id' => $id]);
    }

    /**
     * Contacts who may be sent marketing e-mail.
     *
     * The unsubscribed are excluded here, in the query, rather than left to each caller to
     * remember. A filter that has to be applied by hand at every call site is a filter that
     * will be missed at one of them.
     *
     * @return list<array<string,mixed>>
     */
    public function mailable(int $limit = 500, int $offset = 0): array
    {
        return $this->db->all(
            "SELECT * FROM crm_contacts
             WHERE archived = 0 AND unsubscribed_at IS NULL AND email <> ''
             ORDER BY id LIMIT " . max(1, min(2000, $limit)) . ' OFFSET ' . max(0, $offset)
        );
    }

    public function archive(int $id): void
    {
        $this->db->update('crm_contacts', ['archived' => 1, 'updated_at' => $this->clock->now()], ['id' => $id]);
    }
}
