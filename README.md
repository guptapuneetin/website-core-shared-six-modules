# Website Core + Six Modules

A shared PHP core and six independent business modules, built to run on ordinary shared
hosting without a build step, a framework, or a Node toolchain.

[![tests](https://img.shields.io/badge/tests-355%20passing-brightgreen)](#running-the-tests)
[![php](https://img.shields.io/badge/php-8.2%20%7C%208.3%20%7C%208.4-777bb4)](#requirements)
[![databases](https://img.shields.io/badge/databases-SQLite%20%7C%20MySQL-blue)](#requirements)

| Package | Directory | What it does | Tests |
|---|---|---|---|
| `platform/core` | `core/` | Database, migrations, authentication, settings, queued mail, routing, views, activity log | 67 |
| `platform/crm` | `modules/crm/` | Companies, contacts, enquiries, quotations, sales pipeline | 67 |
| `platform/hrms` | `modules/hrms/` | Employees, leave, attendance, appraisals | 40 |
| `platform/inventory` | `modules/inventory/` | Ledger-based stock: internal stores and an external catalogue | 38 |
| `platform/resume-builder` | `modules/resume-builder/` | Resume normalisation, scoring, improvement suggestions, account storage | 38 |
| `platform/careers` | `modules/careers/` | Vacancies, applications, aggregated openings feed | 43 |
| `platform/seo` | `modules/seo/` | Metadata, structured data, sitemaps, redirects, crawler access | 55 |

**355 tests, 790 assertions, on SQLite and MySQL.** Each package has its own README with the reasoning behind its
design; this file covers what they share.

---

## What this is, and what it is not

**It is a set of libraries.** Each module owns a slice of business logic, its database tables
and its own tests. You call it from your own pages.

**It is not a framework or a finished application.** There are no controllers, no templates
and no admin screens. `Router`, `Request` and `Response` live in the core, but no module
ships a front end: what a page looks like and which URLs it lives at are decisions per
install, and a half-opinionated front end is worse than none at all.

**It expects nothing exotic.** PHP, a database, and a directory the web server can serve.
No build step, no compiled assets, no queue daemon. That constraint is deliberate — these are
written to be deployable on the shared cPanel hosting that most small organisations actually
have, and to still be maintainable there in three years.

---

## Requirements

- **PHP 8.2 or newer**, with `pdo`, `json` and `mbstring`
- **SQLite** (nothing to install) or **MySQL 5.7+ / MariaDB 10.3+**
- `intl` is optional — without it, accented characters are dropped from slugs rather than
  transliterated (`Café` becomes `caf` instead of `cafe`)
- Composer is optional. See [running the tests](#running-the-tests).

---

## Why one core instead of six standalone products

Each module is a separate package and can be installed on its own. All six require
`platform/core`, so installing two of them on one site gives **one set of users and one
sign-in**, not two.

That is the whole argument. Six copies of the login is six places a password-handling bug has
to be fixed, and the first one anybody forgets becomes the way in. Sessions, CSRF tokens,
password hashing and sign-in throttling are written once, tested once, and fixed once.

A module only ever adds its own tables, prefixed with its own short name (`crm_`, `hr_`,
`inv_`, `rb_`, `cr_`, `seo_`). Migrations are keyed by `(module, version)`, so two modules can
both ship a `001_` without colliding, and each is applied exactly once per install.

---

## Installing

### With Composer

```bash
composer require platform/core platform/crm          # or whichever modules you need
cp vendor/platform/core/config.example.php config.php
php vendor/platform/crm/bin/migrate.php config.php   # runs the core's migrations first
```

### From this repository

```bash
git clone <this repository>
cd website-core-shared-six-modules
composer install                 # resolves core and modules as local path packages
cp core/config.example.php config.php
php modules/crm/bin/migrate.php config.php
```

`config.php` holds credentials. **Keep it outside the web root**, or deny it in the server
configuration. Every value can be overridden by an environment variable named after its
dotted key in upper case — `DATABASE_HOST`, `MAIL_FROM_ADDRESS` — which is how a container or
a managed host supplies secrets without a file on disk.

### Before any non-production copy is opened in a browser

Set `mail.suppress` to `true` in that copy's `config.php`.

A staging install with a copy of the live database will otherwise mail real customers the
moment anything fires a notification — a password reset, an application acknowledgement, a
lead reminder. Set it before the copy is first loaded, not after.

---

## Using it

```php
use Platform\Core\App;
use Platform\Crm\{Companies, Contacts, Enquiries, Quotations};

$app = App::boot(__DIR__ . '/config.php');

$app->db();        // Platform\Core\Database\Connection
$app->auth();      // registration, sign-in, tokens
$app->settings();  // runtime settings an administrator can change
$app->mailer();    // queued outgoing mail
$app->logger();    // activity log
$app->view();      // plain PHP templates, escaped by default

$companies = new Companies($app->db(), $app->clock);
```

Services are built on first use, so a page that only renders a template never opens a
database connection.

**Write methods return errors; they do not throw.** The caller is almost always a form, and a
field-keyed array of messages is what a form needs:

```php
[$companyId, $errors] = $companies->create(['name' => 'Acme Instruments', 'city' => 'Pune']);
if ($errors !== []) {
    // re-render the form with $errors beside the fields they belong to
}
```

Exceptions are reserved for things a caller cannot sensibly handle — a missing config file, an
unsafe SQL identifier, a database that will not open.

---

## Running the tests

```bash
php tools/run-all-tests.php     # every package, one process each
composer test                   # the same thing
```

Or one package at a time:

```bash
cd modules/crm && php tests/run.php
cd modules/crm && php tests/run.php Quotations   # a single class
```

Each package also carries a `phpunit.xml`, so `vendor/bin/phpunit` runs the identical test
files wherever Composer is available.

**Why there are two runners.** These modules deploy onto shared hosts that often have PHP and
no Composer, and a suite that cannot be run on the server it is deployed to does not get run.
`tests/run.php` needs nothing installed; a small shim under `tests/shim/` supplies the handful
of PHPUnit assertions the suites use, and is loaded only when PHPUnit is absent.

### Running them against MySQL

The suites default to in-memory SQLite so they need nothing installed, and run against MySQL
when told to:

```bash
DB_DRIVER=mysql DB_HOST=127.0.0.1 DB_DATABASE=platform_test DB_USERNAME=root DB_PASSWORD= \
  php tools/run-all-tests.php
```

CI runs this on every push, and that job earns its place. The first time it ran, **all 348
tests failed on MySQL** — the packages could not be installed there at all — while every
SQLite job passed. Four separate incompatibilities, each of which is invisible to a
SQLite-only suite:

| What | Why it only shows on MySQL |
|---|---|
| `CREATE INDEX IF NOT EXISTS` | SQLite-only syntax; MySQL rejects it outright. Replaced by `Connection::ensureIndex()`, which checks first and then uses portable syntax. |
| `TEXT NOT NULL DEFAULT ''` | MySQL rejects a literal default on a TEXT column. Those columns are nullable now; every reader casts to string, where null and `''` are the same. |
| Transactions around DDL | MySQL commits the open transaction implicitly as soon as DDL runs, so `commit()` threw "There is no active transaction" and failed work that had succeeded. Now guarded by `inTransaction()`. |
| `LIKE ? ESCAPE '\'` | MySQL treats a backslash as an escape inside the string literal itself, making the clause a syntax error. The escape character is now `!`, literal on both. |

A fifth was found earlier by reading rather than running: **MySQL parses but silently ignores
an inline column-level `REFERENCES` on InnoDB**, so an `ON DELETE CASCADE` written that way
passes every SQLite test and quietly keeps orphan rows in production. Every foreign key is now
a table-level `FOREIGN KEY` clause.

That one is the argument for the whole job. Reading carefully caught the quiet bug; only
running the tests caught the four loud ones. Both suites now pass on both engines.

---

## Decisions that hold across every module

Each is enforced in code and pinned by at least one test. They are collected here because they
are the parts a newcomer most often undoes by accident.

### Money and quantities are integers

Amounts are a whole number of minor units (paise, cents) and tax rates are basis points
(18% = 1800). Leave days are hundredths (a half day is 50). Floating point cannot represent
0.1 exactly, so a total summed from float lines drifts, and the drift surfaces as a penny
missing while somebody reconciles an invoice against a bank statement with no idea where it
went.

### Timestamps are UTC strings

SQLite has no date type, and a sortable ISO-8601 string behaves identically on both engines.
Convert on display, never in storage. A platform sold to clients in several countries cannot
keep timestamps in whichever zone the server happens to be set to.

### Derived numbers stay derived

Stock on hand is summed from an append-only ledger of movements. Quotation totals are
recomputed from their lines, and a total supplied by a caller is ignored. A stored copy of a
derived number is a cache that will one day disagree with its source, and when it does there
is no way to find out which is right.

Where a cache is needed for speed (`inv_stock_cache`), it is rebuildable from the ledger at
any time and is never read by the function that answers "how much is there".

### Records with history are archived, not deleted

Customers, employees, applications. A customer with enquiries and quotations cannot be removed
without either orphaning that history or deleting it, and nobody makes that trade knowingly at
the moment they click a tidy-up button. Where a genuine delete exists (`Companies::purge()`,
for a record created in error) it detaches the documents rather than removing them — the
record of something that left the building survives.

### Documents that have left the building are immutable

An issued quotation is not edited; it is superseded by a revision, and both survive with their
own references. A mistaken stock movement is corrected by a reversing movement pointing at the
original, not by editing it. The customer holds a copy, and silently changing ours means the
two no longer agree — discovered at the worst possible moment, when somebody disputes a price.

### Fixed lists, not free text, for anything that gets counted

Pipeline stages, application stages, movement kinds, employment types. Free-text stages cannot
be counted, and "Quoted" / "quoted" / "Quote sent" become three columns on one board. An
unrecognised value is refused, or falls back to a safe default on creation — never stored.

### Nothing is published by forgetting a field

Inventory items are `internal` until published deliberately. Vacancies are drafts until
published. Structured data omits every field it was not given. Anything that must be opted
into cannot leak by omission.

### Loops are refused at creation, not discovered at request time

Reporting lines and URL redirects both walk the proposed chain before accepting it. A loop in
a reporting line makes every traversal of the hierarchy run forever; a loop in a redirect is an
infinite redirect in somebody's browser.

### Every refusal explains itself

A rejected leave request, a lost enquiry and a rejected job application all require a reason,
because the record is read later by somebody who was not there — often the person it is about.
A score from the resume builder always comes with the specific changes that would raise it; a
number with no attached action makes somebody feel worse without helping.

---

## Security decisions worth knowing

- **Passwords** go through `password_hash()` with the current default and are rehashed on
  sign-in when PHP's default moves on. A wrong password and an unknown address return the same
  result and take about the same time, so the sign-in form cannot be used to discover which
  addresses have accounts.
- **Tokens are stored hashed.** A leaked database should not hand over working password-reset
  links. Tokens work once, and a resend invalidates the earlier link.
- **Throttling counts per address and per IP**, with a much looser IP limit — per address alone
  lets an attacker spray many accounts; per IP alone locks out everybody behind a shared office
  connection.
- **SQL is always parameterised.** `Connection` has no method that takes a fragment of SQL
  assembled from input; table and column names are pattern-checked because identifiers cannot
  be bound. `update()` and `delete()` refuse to run without a where clause.
- **Ownership is checked on every read and write of user-owned records**, not inferred from
  the id in the request. A resume id arrives from the browser.
- **Templates escape by default.** `View` escapes everything passed in; a template needing raw
  markup has to ask for it explicitly.
- **No Content-Security-Policy is set here.** A useful policy depends on what each install's
  pages actually load; a wrong one either breaks the site or is permissive enough to be
  pointless. Each install sets its own.
- **`X-Forwarded-For` is believed only from a configured proxy.** It is a list the client can
  prepend to, so trusting it unconditionally defeats per-IP throttling. Leave
  `security.trusted_proxies` empty when there is no reverse proxy.
- **`robots.txt` does not block signed-in areas.** Blocking a path stops a crawler reading the
  `X-Robots-Tag: noindex` header on it, so the page can still be indexed from an inbound link
  and now cannot be told not to be. Serve `noindex` and leave the path crawlable.

---

## Repository layout

```
.
├── core/                     platform/core — required by every module
│   ├── src/
│   │   ├── Auth/             registration, sign-in, tokens, throttling
│   │   ├── Database/         Connection, Migrator
│   │   ├── Http/             Request, Response, Router, Session, Csrf
│   │   ├── Support/          Clock, Str, Logger
│   │   ├── Testing/          TestDatabase — lets the suites run on either engine
│   │   ├── App.php           the service container
│   │   ├── Config.php        configuration, environment-overridable
│   │   ├── Mailer.php        queued mail
│   │   ├── Settings.php      runtime settings
│   │   └── View.php          plain PHP templates, escaped
│   ├── migrations/           users, tokens, attempts, settings, mail queue, activity log
│   ├── tests/                67 tests, plus the no-dependency runner and its shim
│   ├── bin/migrate.php
│   └── config.example.php
├── modules/
│   ├── crm/  hrms/  inventory/  resume-builder/  careers/  seo/
│   │   ├── src/  migrations/  tests/  bin/migrate.php  README.md
├── tools/run-all-tests.php   every package, one process each
├── .github/workflows/        SQLite on 8.2–8.4, MySQL 8, syntax check
└── composer.json             path repositories, so the modules resolve locally
```

---

## Writing a new module

1. Add a directory under `modules/`, with a `composer.json` requiring `platform/core`.
2. Put migrations in `migrations/`, named `001_description.php`, each returning a callable
   that takes the `Connection`. **Never edit a released migration** — a change is a new file,
   because an edit does not re-run on an install that already applied it, so two installs
   silently diverge.
3. Prefix your tables with something short and unique to the module.
4. Register under your own module name: `$app->migrate('yourmodule', __DIR__ . '/migrations')`.
5. Declare foreign keys as table-level `FOREIGN KEY` clauses, for the MySQL reason above.
6. Check `Csrf::check($request->input('_csrf'))` on every POST.
7. Copy `tests/run.php` and `tests/shim/` from an existing module, and use
   `TestDatabase::config()` so the suite runs on both engines.

---

## Licence

Published for reading. `LICENSE` grants no rights to use the code — see that file, which
explains what to replace it with if you intend others to be able to use this.
