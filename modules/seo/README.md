# platform/seo

Metadata, structured data, sitemaps, redirects and crawler access — for search engines and
for the AI assistants that increasingly answer questions *about* a site rather than linking to
it. Built on [`platform/core`](../../core).

## Install

```bash
composer require platform/seo
php bin/migrate.php config.php
```

## Using it

```php
use Platform\Core\App;
use Platform\Seo\{Meta, Sitemap, Redirects, StructuredData};

$app  = App::boot(__DIR__ . '/config.php');
$meta = new Meta($app->db(), 'https://example.com', 'Example Labs', $app->clock);

// In a page template
$tags = $meta->forPath($request->path, ['title' => $product['name'], 'description' => $product['description']]);
echo StructuredData::script(StructuredData::product([
    'name' => $product['name'], 'sku' => $product['sku'], 'url' => $meta->absolute($path),
    // Price and availability only where they are actually known — see below.
]));
```

## The decisions worth knowing

**Only overrides are stored, never a row per page.** A row per page goes stale the moment a
page is renamed, and then nobody can tell an intentional title from a leftover one. Everything
else is generated from what the page already knows.

**Problems are reported, not fixed.** Truncating a long title produces "Anti-CD3 Monoclonal
Antibody — Research Grade Reag", which is worse than a long title, and a generated description
is usually worse than none. `problems()` says what is wrong, how long it is, and what the
consequence is, then lets a person decide.

**The site name is appended only when it is not already in the title.** "Example Labs —
Example Labs" is the commonest title bug there is.

**Structured data invents nothing.** Every builder publishes what the caller supplied and
omits what is missing. `offers` appears only with a real price *and* currency — a bare number
is not a price, since which currency it is in changes it by a factor of eighty — and
`availability` only when stated. "InStock" by default is the single most common false claim in
product markup, and for prices and availability a wrong field can be an actionable
misrepresentation rather than just an error.

**`script()` uses `JSON_HEX_TAG`.** Without it a value containing `</script>` closes the tag
early and the remaining JSON becomes markup the browser executes.

**A sitemap lists only pages that can actually be indexed.** `add()` refuses a page carrying
`noindex` and returns `false`, so a caller building from a loop can count what was left out
instead of assuming everything went in. Listing a page that tells crawlers not to index it is
a contradiction they report as an error. Invalid priorities, change frequencies and dates are
omitted rather than published, because one invalid value fails the whole document.

**URLs are escaped on output.** An ampersand breaks the XML, and a crawler reports a malformed
sitemap and ignores all of it.

**`robots.txt` does not block signed-in areas, and does not block AI crawlers by default.**
Blocking a path stops a crawler reading the `X-Robots-Tag: noindex` header on it, so the page
can still be indexed from an inbound link and now cannot be told not to be — serve `noindex`
and leave the path crawlable. Whether to allow AI crawlers is the site owner's decision; a
default either way would make it silently on their behalf. Pass what you want blocked; newlines
in agent names are stripped so a caller cannot append directives.

**Redirect loops are refused at creation, not followed at request time**, and resolution is
bounded anyway because an import or a hand edit can still produce one. A destination with any
scheme other than `http(s)` is refused rather than normalised — `javascript:alert(1)` would
otherwise be stored as `/alert(1)`, a silent rewrite nobody discovers until the redirect goes
nowhere. The home page cannot be redirected from here: almost always a mistake, and the one
that takes the whole site down.

**Redirect hits are counted**, because a redirect table only ever grows and somebody has to
decide what to retire. `unused()` lists those that have never fired — not deleted
automatically, since a seasonal page's redirect may be dormant for months.

## For AI answers specifically

Structured data is read before prose by an assistant summarising a page, because it states
plainly what the page's layout only implies. In practice that means:

- `StructuredData::faq()` is the format assistants quote most readily — a question and its
  answer need no interpretation. An empty FAQ produces nothing rather than an empty shell that
  claims a section the page does not have.
- `organisation()` with `sameAs` is what ties a site to its other profiles, which is how an
  assistant decides two names are one organisation.
- Accuracy matters more here than completeness. An assistant restating a fabricated price or
  availability does so with more confidence than the page ever did.

## Tests

```bash
composer test        # PHPUnit
php tests/run.php    # plain PHP (expects the core at ../../core)
```

55 tests covering override precedence, path normalisation, advisory length reporting, sitemap
exclusion and escaping, robots.txt injection, every "invent nothing" rule in the structured
data, script-tag escaping, and redirect loops, schemes and hit counting.
