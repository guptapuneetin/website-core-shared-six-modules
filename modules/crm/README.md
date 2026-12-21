# platform/crm

Companies, the people at them, enquiries, quotations and a sales pipeline. Built on
[`platform/core`](../../core), which supplies the database layer, users and sign-in, so
installing the CRM alongside another module gives one set of users, not two.

## Install

```bash
composer require platform/crm
php bin/migrate.php config.php
```

## Using it

```php
use Platform\Core\App;
use Platform\Crm\{Companies, Contacts, Enquiries, Quotations, Money};

$app = App::boot(__DIR__ . '/config.php');
$companies  = new Companies($app->db(), $app->clock);
$contacts   = new Contacts($app->db(), $app->clock);
$enquiries  = new Enquiries($app->db(), $app->clock);
$quotations = new Quotations($app->db(), $app->clock);
```

Every write method returns errors rather than throwing, because the caller is usually a form
and a field-keyed array of messages is what a form needs:

```php
[$companyId, $errors] = $companies->create(['name' => 'Acme Instruments', 'city' => 'Pune']);
if ($errors !== []) { /* re-render the form with $errors */ }
```

Taking an enquiry from a public form, without requiring an account:

```php
[$contactId] = $contacts->findOrCreate([
    'name' => $request->input('name'),
    'email' => $request->input('email'),
    'phone' => $request->input('phone'),
]);
[$enquiryId, $errors] = $enquiries->create(
    ['contact_id' => $contactId, 'subject' => $request->input('subject'), 'body' => $request->input('message')],
    $lines
);
```

## The decisions worth knowing

**Money is an integer of minor units.** Floating point cannot represent 0.1 exactly, so a
total summed from float lines drifts and a client reconciling against a bank statement finds
a penny missing with no explanation. Tax rates are basis points (18% = 1800) for the same
reason. Use `Money` for arithmetic and formatting.

**An issued quotation is never edited.** The customer holds a copy; changing ours silently
means the two disagree, which is discovered when somebody disputes a price. `setItems()`
refuses on anything issued. To change a price, `revise()` — it supersedes the original and
keeps both, each with its own reference.

**Totals are always recomputed from the lines**, never taken from input. Tax is rounded per
line and summed, not applied to the subtotal, so the document's own arithmetic adds up when a
customer checks it.

**Pipeline stages are a fixed list.** Free-text stages cannot be counted, and
"Quoted"/"quoted"/"Quote sent" become three columns on one board. `Enquiries::STAGES` is the
list; `move()` refuses anything else.

**Won and lost are terminal, and losing requires a reason.** Reopening is its own action, so
a closed figure in a report cannot change as a side effect of dragging a card. A lost enquiry
with no reason teaches nothing, and the reason is never recovered later.

**Companies and contacts are archived, not deleted.** A customer with history cannot be
removed without either orphaning it or deleting it, and nobody makes that trade knowingly.
`purge()` exists for a record created in error and detaches enquiries and quotations rather
than deleting them — the record of a document that left the building survives.

**An unsubscribe is a timestamp on the contact**, not a deleted row. A deleted contact is
re-added by the next import and starts receiving mail again. `mailable()` applies the filter
in the query, because a filter each caller must remember is one that will be missed.

**A contact need not have a user account**, and the same address may appear once per company
the person works for. Most people who send an enquiry never register; requiring an account
would mean turning enquiries away or inventing accounts nobody asked for.

**References (`ENQ-2026-0001`, `QTN-2026-0001`) are derived from the highest existing
reference**, not a row count, so deleting a record cannot make two live documents share a
number. Deleting the *most recent* record does free its number — acceptable only because an
issued quotation is superseded, never deleted. If deleting issued documents is ever allowed,
this needs a separate counter table.

## Scheduled tasks

```php
$quotations->expireOverdue();   // issued quotations past their validity date
$enquiries->stale(7);           // open enquiries nobody has touched for a week
```

Without the first, stale quotations inflate the pipeline and invite somebody to honour an old
price.

## Tests

```bash
composer test        # PHPUnit
php tests/run.php    # plain PHP, no dependencies (expects the core at ../../core)
```

67 tests covering money arithmetic, the issued-quotation lock, revisions, pipeline
transitions, duplicate handling, LIKE escaping and cascade behaviour.
