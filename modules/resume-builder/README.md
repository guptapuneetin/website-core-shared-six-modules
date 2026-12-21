# platform/resume-builder

A resume builder that saves to a signed-in account, scores what it is given, and says
specifically what to fix. Built on [`platform/core`](../../core) for users and sign-in.

## Install

```bash
composer require platform/resume-builder
php bin/migrate.php config.php
```

## Using it

```php
use Platform\Core\App;
use Platform\ResumeBuilder\{Resume, Scorer, Store};

$app   = App::boot(__DIR__ . '/config.php');
$store = new Store($app->db(), new Scorer(), $app->clock);

$resume = Resume::fromArray($request->all());      // from a form, a parser or an import
[$id, $errors] = $store->save($userId, $resume);

$result = (new Scorer())->score($resume);
// ['score' => 72, 'max' => 100, 'suggestions' => [['section' => 'bullets', 'marks' => 8, 'fix' => '…'], …]]
```

## The decisions worth knowing

**One shape in, one shape out.** `Resume::fromArray()` normalises whatever arrives — a typed
form, an upload parser, an import — into a single structure, accepting the field-name
variants each produces (`role`/`title`, `company`/`employer`, `degree`/`qualification`).
Without that, every consumer downstream has to guess. HTML is stripped and `javascript:`
links are dropped here, at the boundary, rather than trusted to every renderer, PDF generator
and export.

**Dates keep the granularity people write.** `2022-04` or `2022`, never a full date — storing
one would invent a day nobody supplied and then show it back to them.

**Every lost mark names a specific fix.** A score with no attached action is a number that
makes somebody feel worse without helping. A test asserts that clearing every suggestion
closes the gap exactly, so the headline figure is always reachable.

**The checks are mechanical, never judgements about the person.** Whether a bullet opens with
a verb or carries a number is checkable; whether somebody is a good candidate is not, and a
tool that implies otherwise does harm with false authority.

**Quantification asks for a figure in a third of bullets, not all of them** — and the
suggestion says outright that an invented figure is worse than none. Insisting on a number
everywhere produces made-up ones.

**Length is not scored.** An earlier version counted words; it marked a tight, complete resume
down for being exactly as long as it should be, and it measured nothing the summary, bullet,
skills and experience checks do not already measure. Those five marks now go to a check for
roles listed with nothing under them, which nothing else catches.

**Resumes belong to accounts, and ownership is checked on every read and write.** The id
arrives from the browser; without the check a candidate could load or overwrite somebody
else's resume by changing a number in a form. This is tested from both directions.

**An oversized resume is refused, not truncated** — truncating saves something that silently
differs from what the candidate wrote. `MAX_BYTES` is deliberately set *below* what the
per-section caps allow, because a limit that cannot be reached is not a limit; it reads as
protection and gives none.

**One account cannot keep unlimited resumes.** On shared hosting, one account filling the
database takes the site down for everybody. Somebody at the limit can still edit what they
already have.

**Training is suggested for gaps, matched case-insensitively against listed skills**, so
nobody is told to learn what they have just said they know. The suggestions live in a table
rather than in code, so an install can replace them for its own field without a deploy.

## Tests

```bash
composer test        # PHPUnit
php tests/run.php    # plain PHP (expects the core at ../../core)
```

38 tests covering normalisation and its field aliases, HTML and `javascript:` stripping,
score-to-suggestion consistency, plural agreement in the messages, cross-account access, the
byte and per-account caps, and training matching.
