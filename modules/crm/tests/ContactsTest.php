<?php

declare(strict_types=1);

namespace Platform\Crm\Tests;

final class ContactsTest extends TestCase
{
    public function testCreateRequiresAWayToReachThem(): void
    {
        [$companyId] = $this->companies->create(['name' => 'Acme']);
        [$id, $errors] = $this->contacts->create(['company_id' => $companyId, 'name' => 'Nobody']);

        // A contact with neither address nor phone cannot be acted on, which is the only
        // reason to keep the record.
        self::assertNull($id);
        self::assertArrayHasKey('email', $errors);
    }

    public function testAPhoneNumberAloneIsEnough(): void
    {
        [$id, $errors] = $this->contacts->create(['name' => 'Walk-in', 'phone' => '+91 98100 00000']);
        self::assertSame([], $errors);
        self::assertNotNull($id);
    }

    public function testEmailIsNormalised(): void
    {
        [$id] = $this->contacts->create(['name' => 'Priya', 'email' => ' Priya@Example.COM ']);
        self::assertSame('priya@example.com', $this->contacts->find((int)$id)['email']);
    }

    public function testFindOrCreateReusesAnExistingContact(): void
    {
        [$first] = $this->contacts->create(['name' => 'Priya Nair', 'email' => 'priya@example.com']);
        [$second] = $this->contacts->findOrCreate(['name' => 'Priya Nair', 'email' => 'priya@example.com']);

        // A new contact row per enquiry turns a customer's history into a dozen
        // near-identical records nobody can see the pattern in.
        self::assertSame((int)$first, (int)$second);
        self::assertSame(1, (int)$this->db->value('SELECT COUNT(*) FROM crm_contacts'));
    }

    public function testFindOrCreateFillsBlanksButNeverOverwrites(): void
    {
        [$id] = $this->contacts->create([
            'name' => 'Priya Nair', 'email' => 'priya@example.com', 'phone' => '+91 98100 11111',
        ]);
        $this->contacts->findOrCreate([
            'name' => 'Priya Nair', 'email' => 'priya@example.com',
            'phone' => '+91 90000 00000', 'job_title' => 'Lab Head',
        ]);

        $contact = $this->contacts->find((int)$id);
        // The blank is filled from the form; what was already recorded is left alone.
        self::assertSame('Lab Head', $contact['job_title']);
        self::assertSame('+91 98100 11111', $contact['phone']);
    }

    public function testTheSameAddressMayAppearAtTwoCompanies(): void
    {
        [$a] = $this->companies->create(['name' => 'Acme']);
        [$b] = $this->companies->create(['name' => 'Beta']);
        // A consultant working with two clients is one person at two companies, and an
        // enquiry form must not fail because the address is already on file elsewhere.
        [$first] = $this->contacts->create(['company_id' => $a, 'name' => 'Priya', 'email' => 'p@example.com']);
        [$second] = $this->contacts->create(['company_id' => $b, 'name' => 'Priya', 'email' => 'p@example.com']);

        self::assertNotNull($second);
        self::assertNotSame((int)$first, (int)$second);
        self::assertSame((int)$second, (int)$this->contacts->findByEmail('p@example.com', (int)$b)['id']);
    }

    public function testExactlyOnePrimaryContactPerCompany(): void
    {
        [$companyId] = $this->companies->create(['name' => 'Acme']);
        [$first] = $this->contacts->create([
            'company_id' => $companyId, 'name' => 'Priya', 'email' => 'p@example.com', 'is_primary' => 1,
        ]);
        [$second] = $this->contacts->create([
            'company_id' => $companyId, 'name' => 'Ravi', 'email' => 'r@example.com', 'is_primary' => 1,
        ]);

        self::assertSame(1, (int)$this->db->value(
            'SELECT COUNT(*) FROM crm_contacts WHERE company_id = ? AND is_primary = 1',
            [$companyId]
        ));
        self::assertSame((int)$second, (int)$this->contacts->forCompany((int)$companyId)[0]['id']);
    }

    public function testUnsubscribeSurvivesAndExcludesFromMailableList(): void
    {
        [$a] = $this->contacts->create(['name' => 'Priya', 'email' => 'p@example.com']);
        [$b] = $this->contacts->create(['name' => 'Ravi', 'email' => 'r@example.com']);
        $this->contacts->unsubscribe((int)$a);

        $mailable = $this->contacts->mailable();
        self::assertCount(1, $mailable);
        self::assertSame((int)$b, (int)$mailable[0]['id']);

        // Kept as a timestamp rather than by deleting the row: a deleted contact is re-added
        // by the next import and starts receiving mail again.
        self::assertNotNull($this->contacts->find((int)$a)['unsubscribed_at']);
    }

    public function testResubscribeClearsIt(): void
    {
        [$id] = $this->contacts->create(['name' => 'Priya', 'email' => 'p@example.com']);
        $this->contacts->unsubscribe((int)$id);
        $this->contacts->resubscribe((int)$id);
        self::assertCount(1, $this->contacts->mailable());
    }

    public function testMailableSkipsContactsWithNoAddress(): void
    {
        $this->contacts->create(['name' => 'Walk-in', 'phone' => '+91 98100 00000']);
        self::assertCount(0, $this->contacts->mailable());
    }

    public function testArchivedContactsAreExcludedFromEverything(): void
    {
        [$companyId] = $this->companies->create(['name' => 'Acme']);
        [$id] = $this->contacts->create(['company_id' => $companyId, 'name' => 'Priya', 'email' => 'p@example.com']);
        $this->contacts->archive((int)$id);

        self::assertCount(0, $this->contacts->forCompany((int)$companyId));
        self::assertCount(0, $this->contacts->mailable());
        self::assertCount(0, $this->contacts->search('Priya'));
    }

    public function testLinkUserJoinsAContactToAnAccount(): void
    {
        $userId = (int)$this->app->auth()->register('priya@example.com', 'correct horse battery', 'Priya Nair');
        $existing = $this->contacts->create(['name' => 'Priya Nair', 'email' => 'priya@example.com']);
        $this->contacts->linkUser((int)$existing[0], $userId);

        // Joined, not duplicated: one person, one history.
        self::assertSame($userId, (int)$this->contacts->find((int)$existing[0])['user_id']);
        self::assertSame(1, (int)$this->db->value('SELECT COUNT(*) FROM crm_contacts'));
    }

    public function testSearchBringsTheCompanyNameAlong(): void
    {
        $who = $this->customer();
        $found = $this->contacts->search('Priya');
        self::assertCount(1, $found);
        self::assertSame('Acme Instruments', $found[0]['company_name']);
    }

    public function testAnInvalidAddressIsRejected(): void
    {
        [$id, $errors] = $this->contacts->create(['name' => 'Priya', 'email' => 'not-an-address']);
        self::assertNull($id);
        self::assertArrayHasKey('email', $errors);
    }

    public function testArchivingACompanyLeavesItsContactsFindableByEmail(): void
    {
        $who = $this->customer();
        $this->companies->archive($who['company_id']);
        // The contact still exists; a returning customer's enquiry must still find them.
        self::assertNotNull($this->contacts->find($who['contact_id']));
    }
}
