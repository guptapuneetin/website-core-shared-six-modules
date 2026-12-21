<?php

declare(strict_types=1);

namespace Platform\Crm\Tests;

final class CompaniesTest extends TestCase
{
    public function testCreateAndFind(): void
    {
        [$id, $errors] = $this->companies->create(['name' => 'Acme Instruments', 'city' => 'Pune']);
        self::assertSame([], $errors);
        self::assertSame('acme-instruments', $this->companies->find((int)$id)['slug']);
        self::assertNotNull($this->companies->findBySlug('acme-instruments'));
    }

    public function testNameIsRequired(): void
    {
        [$id, $errors] = $this->companies->create(['name' => '   ']);
        self::assertNull($id);
        self::assertArrayHasKey('name', $errors);
    }

    public function testDuplicateNameIsReportedButNotRefused(): void
    {
        $this->companies->create(['name' => 'Acme Instruments']);
        [$id, $errors] = $this->companies->create(['name' => 'Acme Instruments']);

        // Two real companies can share a name; refusing the second is worse than a duplicate
        // somebody can merge. The caller shows the warning and may continue.
        self::assertNull($id);
        self::assertArrayHasKey('name_duplicate', $errors);
        self::assertArrayNotHasKey('name', $errors);
    }

    public function testSlugsAreMadeUniqueWithoutRefusingTheRecord(): void
    {
        [$first] = $this->companies->create(['name' => 'Acme Instruments']);
        $this->companies->archive((int)$first);
        // The archived name no longer clashes, but the slug still exists and must not collide.
        [$second] = $this->companies->create(['name' => 'Acme Instruments']);
        self::assertSame('acme-instruments-2', $this->companies->find((int)$second)['slug']);
    }

    public function testJavascriptUrlsAreRejected(): void
    {
        // A javascript: URL in a profile field becomes a click-through XSS on the page that
        // renders it as a link.
        [$id] = $this->companies->create([
            'name' => 'Dodgy Ltd', 'website' => 'javascript:alert(document.cookie)',
        ]);
        self::assertSame('', $this->companies->find((int)$id)['website']);
    }

    public function testABareDomainBecomesAnHttpsUrl(): void
    {
        [$id] = $this->companies->create(['name' => 'Acme', 'website' => 'acme.example']);
        self::assertSame('https://acme.example', $this->companies->find((int)$id)['website']);
    }

    public function testArchivedCompaniesLeaveTheListsButKeepTheirHistory(): void
    {
        $who = $this->customer();
        $this->enquiries->create($who + ['subject' => 'Pricing']);
        $this->companies->archive($who['company_id']);

        self::assertCount(0, $this->companies->search());
        self::assertSame(0, $this->companies->count());
        // The history survives — that is the whole point of archiving rather than deleting.
        self::assertCount(1, $this->enquiries->forCompany($who['company_id']));

        $this->companies->restore($who['company_id']);
        self::assertCount(1, $this->companies->search());
    }

    public function testPurgeKeepsDocumentsThatLeftTheBuilding(): void
    {
        $who = $this->customer();
        [$enquiryId] = $this->enquiries->create($who + ['subject' => 'Pricing']);
        [$quotationId] = $this->quotations->create($who, [
            ['description' => 'A thing', 'quantity' => 1, 'unit_price_minor' => 1000],
        ]);

        $this->companies->purge($who['company_id']);

        self::assertNull($this->companies->find($who['company_id']));
        // The enquiry and quotation survive with their company reference cleared: removing
        // the record of a document that was sent is not something "delete the duplicate"
        // should quietly do.
        self::assertNotNull($this->enquiries->find((int)$enquiryId));
        self::assertNull($this->enquiries->find((int)$enquiryId)['company_id']);
        self::assertNotNull($this->quotations->find((int)$quotationId));
    }

    public function testSearchMatchesNameTaxIdAndCity(): void
    {
        $this->companies->create(['name' => 'Acme Instruments', 'city' => 'Pune', 'tax_id' => '27AABCU9603R1ZM']);
        $this->companies->create(['name' => 'Beta Labs', 'city' => 'Chennai']);

        self::assertCount(1, $this->companies->search('acme'));
        self::assertCount(1, $this->companies->search('Pune'));
        self::assertCount(1, $this->companies->search('27AABCU'));
        self::assertCount(2, $this->companies->search(''));
    }

    public function testWildcardsInASearchTermAreTreatedLiterally(): void
    {
        $this->companies->create(['name' => '100% Pure Reagents']);
        $this->companies->create(['name' => 'Beta Labs']);

        // Without escaping, "%" matches everything and the search silently returns the
        // whole table — which looks like a working search.
        self::assertCount(1, $this->companies->search('100%'));
        self::assertCount(0, $this->companies->search('%Labs%'));
        self::assertCount(1, $this->companies->search('Labs'));
    }

    public function testSearchCanBeFilteredByKind(): void
    {
        $this->companies->create(['name' => 'Acme Instruments', 'kind' => 'customer']);
        $this->companies->create(['name' => 'Supply Co', 'kind' => 'supplier']);

        self::assertCount(1, $this->companies->search('', 'supplier'));
        self::assertSame(1, $this->companies->count('customer'));
    }

    public function testAnUnknownKindFallsBackToCustomerRatherThanBeingStored(): void
    {
        [$id] = $this->companies->create(['name' => 'Acme', 'kind' => 'something-invented']);
        self::assertSame('customer', $this->companies->find((int)$id)['kind']);
    }

    public function testUpdateChangesOnlyTheFieldsGiven(): void
    {
        [$id] = $this->companies->create(['name' => 'Acme Instruments', 'city' => 'Pune', 'notes' => 'Keep me']);
        self::assertSame([], $this->companies->update((int)$id, ['city' => 'Mumbai']));

        $company = $this->companies->find((int)$id);
        self::assertSame('Mumbai', $company['city']);
        self::assertSame('Keep me', $company['notes']);
        self::assertSame('Acme Instruments', $company['name']);
    }

    public function testUpdatingACompanyToItsOwnNameIsNotADuplicate(): void
    {
        [$id] = $this->companies->create(['name' => 'Acme Instruments']);
        self::assertSame([], $this->companies->update((int)$id, ['name' => 'Acme Instruments', 'city' => 'Pune']));
    }
}
