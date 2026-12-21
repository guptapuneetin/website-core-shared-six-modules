# platform/core

The shared foundation the platform modules are built on: database access and migrations,
authentication, settings, queued mail, routing, views and an activity log.

Every module (`platform/crm`, `platform/hrms`, `platform/inventory`, `platform/resume-builder`,
`platform/careers`, `platform/seo`) requires this package. Installing two modules on one site
gives you one set of users and one sign-in, not two.

## Requirements

- PHP 8.2 or newer, with `pdo`, `json` and `mbstring`
- SQLite (nothing to install) or MySQL 5.7+ / MariaDB 10.3+
- `intl` is optional — without it, accented characters are dropped from slugs rather than
  transliterated

## Install

```bash
composer require platform/core
cp vendor/platform/core/config.example.php config.php   # then fill it in
php vendor/platform/core/bin/migrate.php config.php core vendor/platform/core/migrations
```

`config.php` holds credentials. Keep it outside the web root, or deny it in the server
configuration. Any value in it can be overridden by an environment variable named after its
dotted key in upper case (`DATABASE_HOST`, `MAIL_FROM_ADDRESS`), which is how a container or
managed host supplies secrets without a file.

## Using it

```php
use Platform\Core\App;

$app = App::boot(__DIR__ . '/config.php');

$app->db();        // Platform\Core\Database\Connection
$app->auth();      // sign-in, registration, tokens
$app->settings();  // runtime settings an admin can change
$app->mailer();    // queued outgoing mail
$app->logger();    // activity log
$app->view();      // plain PHP templates, escaped by default
```

Services are built on first use, so a page that only renders a template does not open a
database connection.

## What the core decides, and why

**SQL is parameterised, always.** `Connection` has no method that takes a fragment of SQL
assembled from input. Table and column names cannot be bound as parameters, so any that
reach SQL are checked against a strict pattern first. `update()` and `delete()` refuse to run
without a where clause.

**Passwords.** `password_hash()` with the current default, rehashed on sign-in when PHP's
default moves on. A wrong password and an unknown address return the same thing and take
about the same time, so the sign-in form cannot be used to discover which addresses have
accounts.

**Tokens are stored hashed.** A leaked database should not hand over working password-reset
links. Tokens work once and a resend invalidates the earlier link.

**Throttling counts per address and per IP**, with a much looser IP limit — per address alone
lets an attacker spray many accounts, per IP alone locks out everyone behind a shared office
connection.

**Timestamps are UTC strings.** SQLite has no date type, and a sortable ISO-8601 string
behaves identically on both drivers. Convert on display.

**Mail is queued, not sent inline.** A visitor should not wait on an SMTP handshake, and a
queue is a record: a message that never arrived can be told from one that was never
generated.

**`mail.suppress` must be true on every copy that is not the live site.** A staging install
with a copy of the live database will otherwise mail real customers the moment anything
fires a notification. Set it before the copy is first opened in a browser.

**Migrations are keyed by (module, version).** Two modules can both ship a `001_`, and a
module's migrations are applied once per install. A released migration is never edited — a
change is a new file — because an edit does not re-run on an install that already applied it,
so the two installs silently diverge.

**No Content-Security-Policy is set here.** A useful policy depends on what each install's
pages actually load; a wrong one either breaks the site or is permissive enough to be
pointless. Each module sets its own.

**`X-Forwarded-For` is believed only from a configured proxy.** It is a list the client can
prepend to, so trusting it unconditionally defeats per-IP throttling. Leave
`security.trusted_proxies` empty when there is no reverse proxy.

## Tests

```bash
composer test        # PHPUnit, where Composer is available
php tests/run.php    # plain PHP, no dependencies — for a server that has neither
```

Both run the same test files. The plain runner exists because these modules deploy onto
shared hosts that often have PHP and nothing else, and a suite that cannot be run on the
server it is deployed to does not get run.

Tests use an in-memory SQLite database migrated from the real migration files, so a
migration that does not actually run is caught here rather than on a client's server.

## Writing a module

1. `composer require platform/core`.
2. Put migrations in `migrations/`, named `001_description.php`, each returning a callable
   that takes the `Connection`.
3. Register under your own module name: `$app->migrate('crm', __DIR__ . '/migrations')`.
4. Use `$app->view()->render()` for pages; pass `$v` values into templates, which are escaped
   on the way in.
5. Check `Csrf::check($request->input('_csrf'))` on every POST.
