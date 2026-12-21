<?php

declare(strict_types=1);

use Platform\Core\Database\Connection;

/**
 * CRM schema: companies, the people at them, enquiries, quotations and their lines.
 *
 * The shape to notice: a contact belongs to a company, an enquiry belongs to a contact, and
 * a quotation answers an enquiry. That chain is what lets "show me everything about this
 * customer" be one query rather than four guesses, and it is why enquiries carry a
 * contact_id rather than a loose e-mail address.
 *
 * Money is stored in minor units as an integer (paise, cents). Floating point cannot
 * represent 0.1 exactly, so a total summed from float lines drifts, and a client reconciling
 * an invoice against a bank statement finds a penny missing with no explanation.
 *
 * Foreign keys are declared as table-level FOREIGN KEY clauses, not inline on the column.
 * MySQL parses but silently ignores an inline REFERENCES on InnoDB, so an ON DELETE written
 * that way works on SQLite and quietly does nothing on MySQL — the worst kind of difference,
 * because the tests pass and the production database keeps orphans nobody looks for.
 */
return function (Connection $db): void {
    $auto = $db->driver() === 'mysql' ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';

    $db->run("CREATE TABLE IF NOT EXISTS crm_companies (
        id {$auto},
        name VARCHAR(191) NOT NULL,
        slug VARCHAR(191) NOT NULL,
        kind VARCHAR(32) NOT NULL DEFAULT 'customer',
        tax_id VARCHAR(64) NOT NULL DEFAULT '',
        website VARCHAR(255) NOT NULL DEFAULT '',
        address TEXT NOT NULL DEFAULT '',
        city VARCHAR(128) NOT NULL DEFAULT '',
        region VARCHAR(128) NOT NULL DEFAULT '',
        postcode VARCHAR(32) NOT NULL DEFAULT '',
        country VARCHAR(2) NOT NULL DEFAULT '',
        notes TEXT NOT NULL DEFAULT '',
        owner_id INT NULL,
        archived INT NOT NULL DEFAULT 0,
        created_at VARCHAR(25) NOT NULL,
        updated_at VARCHAR(25) NOT NULL
    )");
    $db->run('CREATE UNIQUE INDEX IF NOT EXISTS ux_crm_companies_slug ON crm_companies (slug)');
    $db->run('CREATE INDEX IF NOT EXISTS ix_crm_companies_name ON crm_companies (name)');

    $db->run("CREATE TABLE IF NOT EXISTS crm_contacts (
        id {$auto},
        company_id INT NULL,
        user_id INT NULL,
        name VARCHAR(191) NOT NULL,
        email VARCHAR(191) NOT NULL DEFAULT '',
        phone VARCHAR(48) NOT NULL DEFAULT '',
        job_title VARCHAR(128) NOT NULL DEFAULT '',
        is_primary INT NOT NULL DEFAULT 0,
        unsubscribed_at VARCHAR(25) NULL,
        notes TEXT NOT NULL DEFAULT '',
        archived INT NOT NULL DEFAULT 0,
        created_at VARCHAR(25) NOT NULL,
        updated_at VARCHAR(25) NOT NULL,
        FOREIGN KEY (company_id) REFERENCES crm_companies(id) ON DELETE SET NULL
    )");
    // Not unique: the same person can legitimately appear once per company they work for,
    // and an enquiry form must not fail because an address is already on file elsewhere.
    $db->run('CREATE INDEX IF NOT EXISTS ix_crm_contacts_email ON crm_contacts (email)');
    $db->run('CREATE INDEX IF NOT EXISTS ix_crm_contacts_company ON crm_contacts (company_id)');

    $db->run("CREATE TABLE IF NOT EXISTS crm_enquiries (
        id {$auto},
        reference VARCHAR(32) NOT NULL,
        contact_id INT NULL,
        company_id INT NULL,
        subject VARCHAR(255) NOT NULL DEFAULT '',
        body TEXT NOT NULL DEFAULT '',
        source VARCHAR(64) NOT NULL DEFAULT 'website',
        stage VARCHAR(32) NOT NULL DEFAULT 'new',
        owner_id INT NULL,
        value_minor INT NOT NULL DEFAULT 0,
        currency VARCHAR(3) NOT NULL DEFAULT 'INR',
        due_at VARCHAR(25) NULL,
        closed_at VARCHAR(25) NULL,
        closed_reason VARCHAR(191) NOT NULL DEFAULT '',
        created_at VARCHAR(25) NOT NULL,
        updated_at VARCHAR(25) NOT NULL,
        FOREIGN KEY (contact_id) REFERENCES crm_contacts(id) ON DELETE SET NULL,
        FOREIGN KEY (company_id) REFERENCES crm_companies(id) ON DELETE SET NULL
    )");
    $db->run('CREATE UNIQUE INDEX IF NOT EXISTS ux_crm_enquiries_ref ON crm_enquiries (reference)');
    $db->run('CREATE INDEX IF NOT EXISTS ix_crm_enquiries_stage ON crm_enquiries (stage, created_at)');
    $db->run('CREATE INDEX IF NOT EXISTS ix_crm_enquiries_contact ON crm_enquiries (contact_id)');

    $db->run("CREATE TABLE IF NOT EXISTS crm_enquiry_items (
        id {$auto},
        enquiry_id INT NOT NULL,
        item_code VARCHAR(64) NOT NULL DEFAULT '',
        description VARCHAR(255) NOT NULL DEFAULT '',
        quantity INT NOT NULL DEFAULT 1,
        unit VARCHAR(32) NOT NULL DEFAULT '',
        note VARCHAR(255) NOT NULL DEFAULT '',
        FOREIGN KEY (enquiry_id) REFERENCES crm_enquiries(id) ON DELETE CASCADE
    )");
    $db->run('CREATE INDEX IF NOT EXISTS ix_crm_enquiry_items ON crm_enquiry_items (enquiry_id)');

    $db->run("CREATE TABLE IF NOT EXISTS crm_quotations (
        id {$auto},
        reference VARCHAR(32) NOT NULL,
        enquiry_id INT NULL,
        company_id INT NULL,
        contact_id INT NULL,
        status VARCHAR(32) NOT NULL DEFAULT 'draft',
        currency VARCHAR(3) NOT NULL DEFAULT 'INR',
        subtotal_minor INT NOT NULL DEFAULT 0,
        tax_minor INT NOT NULL DEFAULT 0,
        total_minor INT NOT NULL DEFAULT 0,
        valid_until VARCHAR(25) NULL,
        terms TEXT NOT NULL DEFAULT '',
        issued_at VARCHAR(25) NULL,
        decided_at VARCHAR(25) NULL,
        owner_id INT NULL,
        created_at VARCHAR(25) NOT NULL,
        updated_at VARCHAR(25) NOT NULL,
        FOREIGN KEY (enquiry_id) REFERENCES crm_enquiries(id) ON DELETE SET NULL,
        FOREIGN KEY (company_id) REFERENCES crm_companies(id) ON DELETE SET NULL,
        FOREIGN KEY (contact_id) REFERENCES crm_contacts(id) ON DELETE SET NULL
    )");
    $db->run('CREATE UNIQUE INDEX IF NOT EXISTS ux_crm_quotations_ref ON crm_quotations (reference)');
    $db->run('CREATE INDEX IF NOT EXISTS ix_crm_quotations_status ON crm_quotations (status, created_at)');

    $db->run("CREATE TABLE IF NOT EXISTS crm_quotation_items (
        id {$auto},
        quotation_id INT NOT NULL,
        position INT NOT NULL DEFAULT 0,
        item_code VARCHAR(64) NOT NULL DEFAULT '',
        description VARCHAR(255) NOT NULL DEFAULT '',
        quantity INT NOT NULL DEFAULT 1,
        unit VARCHAR(32) NOT NULL DEFAULT '',
        unit_price_minor INT NOT NULL DEFAULT 0,
        tax_rate_bp INT NOT NULL DEFAULT 0,
        line_total_minor INT NOT NULL DEFAULT 0,
        FOREIGN KEY (quotation_id) REFERENCES crm_quotations(id) ON DELETE CASCADE
    )");
    $db->run('CREATE INDEX IF NOT EXISTS ix_crm_quotation_items ON crm_quotation_items (quotation_id, position)');

    $db->run("CREATE TABLE IF NOT EXISTS crm_notes (
        id {$auto},
        entity VARCHAR(32) NOT NULL,
        entity_id INT NOT NULL,
        user_id INT NULL,
        body TEXT NOT NULL,
        created_at VARCHAR(25) NOT NULL
    )");
    $db->run('CREATE INDEX IF NOT EXISTS ix_crm_notes_entity ON crm_notes (entity, entity_id, id)');
};
