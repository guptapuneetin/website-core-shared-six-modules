# platform/careers

Job openings, applications, and an aggregated feed of vacancies advertised elsewhere. Built
on [`platform/core`](../../core). Pairs with
[`platform/resume-builder`](../resume-builder) — an application can carry a
`resume_id` so a candidate applies with a resume already in their account.

## Install

```bash
composer require platform/careers
php bin/migrate.php config.php
```

## Using it

```php
use Platform\Core\App;
use Platform\Careers\{Vacancies, Applications, OpeningsFeed};

$app          = App::boot(__DIR__ . '/config.php');
$vacancies    = new Vacancies($app->db(), $app->clock);
$applications = new Applications($app->db(), $vacancies, $app->clock);
$feed         = new OpeningsFeed($app->db(), $app->clock);
```

## The decisions worth knowing

**Own vacancies and aggregated openings are separate tables.** One can be applied to here and
is edited by an administrator; the other is a third party's advertisement that must link out
and is replaced wholesale on refresh. One table with a flag would put that distinction into
every query, and the first query that forgot it would invite somebody to apply for a job that
is not ours to fill.

**A vacancy starts as a draft and needs a description to publish.** A half-written vacancy
must not appear because somebody saved it to finish later, and a published one with no
description makes the organisation look careless at the first point of contact.

**A closing date closes the vacancy without anybody remembering to.** `closeExpired()` runs
from a scheduled task — the commonest failure of a careers page is a job that closed months
ago still collecting applications. `openForApplication()` *also* checks the date, because the
task may not have run yet and a candidate must not be able to apply in that window.

**One application per person per vacancy**, enforced by a unique index and checked on
normalised e-mail. A double submission is a mistake, not two candidates; two rows means two
reviewers reading the same person independently.

**Applications are never deleted.** Withdrawal is a timestamp and rejection is a stage. An
organisation that cannot show how it treated applicants cannot answer a complaint about it.
A withdrawn application cannot be moved along, or an interview invitation goes to somebody who
asked not to be contacted — and it sorts last rather than vanishing, so a reviewer sees that
they withdrew instead of wondering where they went.

**Rejection requires a reason.** It tells the next reviewer something, and it is the record
somebody will ask about.

**`awaitingResponse()` is the query that matters.** The real failure in recruitment is a
candidate left without an answer, not a missing report.

### The openings feed

**A feed that yields nothing usable does not replace what is already published.** A source
being down, renamed or reformatted is indistinguishable, from here, from "there are no jobs
today" — and the second reading empties the page. `replaceSource()` refuses an empty or
all-unusable result, returns an explanation, and leaves yesterday's rows in place.

**The refresh is scoped to one source.** Replacing everything would let one feed's failure
wipe another's rows.

**Every row must carry a valid `http(s)` apply URL.** An aggregated listing with nowhere to
send people is a dead end; and this field becomes a link on a page the organisation's name is
on, so `javascript:` and `data:` URLs are dropped along with the row. HTML in titles and
summaries is stripped, and an unreadable closing date is dropped rather than guessed — a wrong
one either hides a live job or advertises a dead one.

**Expired openings are excluded in the query, not by the caller.** An expired advertisement on
a careers page is worse than a shorter list.

**A duplicate slug skips the row rather than failing the refresh**, so the same advertisement
carried by two sources does not break the whole import.

## Scheduled tasks

```php
$vacancies->closeExpired();                       // close vacancies past their date
$feed->replaceSource('gov-portal', $rows);        // refresh one source; check the errors
$feed->pruneExpired();
$applications->awaitingResponse(14);              // candidates with no answer in two weeks
```

Always check the second element of `replaceSource()`'s return. It is the difference between
"the feed is empty today" and "the feed broke and we kept what we had".

## Tests

```bash
composer test        # PHPUnit
php tests/run.php    # plain PHP (expects the core at ../../core)
```

43 tests covering draft gating, closing-date enforcement from both directions, duplicate
applications, withdrawal, stage rules, and the feed's empty-result, per-source, URL-validation
and expiry behaviour.
