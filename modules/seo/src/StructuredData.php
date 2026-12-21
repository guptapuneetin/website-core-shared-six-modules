<?php

declare(strict_types=1);

namespace Platform\Seo;

/**
 * Schema.org JSON-LD.
 *
 * This is the part of SEO that most directly feeds AI answers: an assistant summarising a
 * page reads the structured data before it reads the prose, because the structured data
 * states plainly what the page's own layout only implies.
 *
 * **Nothing here invents a value.** Every builder takes what the caller supplies and omits
 * what is missing. The temptation is to fill a gap with a plausible default — a rating, an
 * availability, a price — and that is how a site ends up making a claim nobody at the
 * organisation made. A field that is absent is a field a search engine ignores; a field that
 * is wrong is a misrepresentation, and for prices and availability it can be an actionable
 * one.
 */
final class StructuredData
{
    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function organisation(array $data): array
    {
        return self::prune([
            '@context'    => 'https://schema.org',
            '@type'       => (string)($data['type'] ?? 'Organization'),
            'name'        => self::text($data['name'] ?? ''),
            'url'         => self::url($data['url'] ?? ''),
            'logo'        => self::url($data['logo'] ?? ''),
            'description' => self::text($data['description'] ?? ''),
            'email'       => self::text($data['email'] ?? ''),
            'telephone'   => self::text($data['telephone'] ?? ''),
            'address'     => self::address($data['address'] ?? []),
            'sameAs'      => self::urls($data['same_as'] ?? []),
        ]);
    }

    /**
     * A product.
     *
     * `offers` appears only when a price is actually supplied. A product marked available at
     * a price nobody set is a claim the organisation did not make, and for a price it is one
     * somebody may try to hold them to.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function product(array $data): array
    {
        $offers = null;
        if (isset($data['price']) && is_numeric($data['price']) && (string)($data['currency'] ?? '') !== '') {
            $offers = self::prune([
                '@type'         => 'Offer',
                'price'         => number_format((float)$data['price'], 2, '.', ''),
                'priceCurrency' => strtoupper((string)$data['currency']),
                'url'           => self::url($data['url'] ?? ''),
                // Only when stated. "InStock" by default is the single most common false
                // claim in product markup.
                'availability'  => self::availability($data['availability'] ?? ''),
            ]);
        }

        return self::prune([
            '@context'    => 'https://schema.org',
            '@type'       => 'Product',
            'name'        => self::text($data['name'] ?? ''),
            'sku'         => self::text($data['sku'] ?? ''),
            'description' => self::text($data['description'] ?? ''),
            'category'    => self::text($data['category'] ?? ''),
            'url'         => self::url($data['url'] ?? ''),
            'brand'       => ($brand = self::text($data['brand'] ?? '')) !== ''
                ? ['@type' => 'Brand', 'name' => $brand] : null,
            'offers'      => $offers,
        ]);
    }

    /**
     * A job posting.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function jobPosting(array $data): array
    {
        return self::prune([
            '@context'           => 'https://schema.org',
            '@type'              => 'JobPosting',
            'title'              => self::text($data['title'] ?? ''),
            'description'        => self::text($data['description'] ?? ''),
            'datePosted'         => self::date($data['date_posted'] ?? ''),
            'validThrough'       => self::date($data['valid_through'] ?? ''),
            'employmentType'     => self::employmentType($data['employment_type'] ?? ''),
            'hiringOrganization' => ($org = self::text($data['organisation'] ?? '')) !== ''
                ? self::prune(['@type' => 'Organization', 'name' => $org, 'sameAs' => self::url($data['organisation_url'] ?? '')])
                : null,
            'jobLocation'        => ($locality = self::text($data['location'] ?? '')) !== ''
                ? ['@type' => 'Place', 'address' => self::prune([
                    '@type'           => 'PostalAddress',
                    'addressLocality' => $locality,
                    'addressCountry'  => self::text($data['country'] ?? ''),
                ])]
                : null,
        ]);
    }

    /**
     * FAQ markup.
     *
     * The format AI assistants quote most readily, because a question and its answer need no
     * interpretation. Entries with an empty question or answer are dropped rather than
     * published as a blank pair.
     *
     * @param list<array{question?:string,answer?:string}> $entries
     * @return array<string,mixed>
     */
    public static function faq(array $entries): array
    {
        $items = [];
        foreach ($entries as $entry) {
            $question = self::text($entry['question'] ?? '');
            $answer = self::text($entry['answer'] ?? '');
            if ($question === '' || $answer === '') {
                continue;
            }
            $items[] = [
                '@type'          => 'Question',
                'name'           => $question,
                'acceptedAnswer' => ['@type' => 'Answer', 'text' => $answer],
            ];
        }

        return $items === [] ? [] : [
            '@context'   => 'https://schema.org',
            '@type'      => 'FAQPage',
            'mainEntity' => $items,
        ];
    }

    /**
     * Breadcrumbs.
     *
     * @param list<array{name?:string,url?:string}> $trail
     * @return array<string,mixed>
     */
    public static function breadcrumbs(array $trail): array
    {
        $items = [];
        $position = 1;
        foreach ($trail as $crumb) {
            $name = self::text($crumb['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $items[] = self::prune([
                '@type'    => 'ListItem',
                'position' => $position++,
                'name'     => $name,
                'item'     => self::url($crumb['url'] ?? ''),
            ]);
        }

        return $items === [] ? [] : [
            '@context'        => 'https://schema.org',
            '@type'           => 'BreadcrumbList',
            'itemListElement' => $items,
        ];
    }

    /**
     * Render as a script tag ready to place in a page.
     *
     * `JSON_HEX_TAG` matters: without it a value containing `</script>` closes the tag early
     * and the rest of the JSON becomes markup.
     *
     * @param array<string,mixed> $schema
     */
    public static function script(array $schema): string
    {
        if ($schema === []) {
            return '';
        }
        $json = json_encode(
            $schema,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );

        return $json === false ? '' : '<script type="application/ld+json">' . $json . '</script>';
    }

    /** @param array<string,mixed> $address @return array<string,mixed>|null */
    private static function address(mixed $address): ?array
    {
        if (!is_array($address) || $address === []) {
            return null;
        }
        $pruned = self::prune([
            '@type'           => 'PostalAddress',
            'streetAddress'   => self::text($address['street'] ?? ''),
            'addressLocality' => self::text($address['city'] ?? ''),
            'addressRegion'   => self::text($address['region'] ?? ''),
            'postalCode'      => self::text($address['postcode'] ?? ''),
            'addressCountry'  => self::text($address['country'] ?? ''),
        ]);

        return count($pruned) > 1 ? $pruned : null;
    }

    private static function availability(mixed $value): string
    {
        return match (strtolower(trim((string)(is_scalar($value) ? $value : '')))) {
            'in-stock', 'in_stock', 'instock'       => 'https://schema.org/InStock',
            'out-of-stock', 'out_of_stock'          => 'https://schema.org/OutOfStock',
            'pre-order', 'preorder'                 => 'https://schema.org/PreOrder',
            'made-to-order', 'backorder'            => 'https://schema.org/BackOrder',
            'low-stock', 'limited'                  => 'https://schema.org/LimitedAvailability',
            default                                 => '',
        };
    }

    private static function employmentType(mixed $value): string
    {
        return match (strtolower(trim((string)(is_scalar($value) ? $value : '')))) {
            'permanent', 'full-time', 'full_time' => 'FULL_TIME',
            'part-time', 'part_time'              => 'PART_TIME',
            'contract', 'temporary'               => 'CONTRACTOR',
            'internship'                          => 'INTERN',
            default                               => '',
        };
    }

    private static function text(mixed $value): string
    {
        $value = is_scalar($value) ? (string)$value : '';

        return trim((string)preg_replace('/\s+/u', ' ', strip_tags($value)));
    }

    private static function url(mixed $value): string
    {
        $value = trim((string)(is_scalar($value) ? $value : ''));

        return preg_match('#^https?://#i', $value) && filter_var($value, FILTER_VALIDATE_URL) ? $value : '';
    }

    /** @return list<string> */
    private static function urls(mixed $values): array
    {
        $out = [];
        foreach (is_array($values) ? $values : [] as $value) {
            $url = self::url($value);
            if ($url !== '') {
                $out[] = $url;
            }
        }

        return $out;
    }

    private static function date(mixed $value): string
    {
        $value = substr(trim((string)(is_scalar($value) ? $value : '')), 0, 10);

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : '';
    }

    /**
     * Drop empty values.
     *
     * This is what keeps the "invent nothing" rule true in practice: a builder can list every
     * field it supports, and the ones the caller did not supply simply are not published.
     *
     * @param array<string,mixed> $schema
     * @return array<string,mixed>
     */
    private static function prune(array $schema): array
    {
        return array_filter(
            $schema,
            static fn(mixed $value): bool => $value !== null && $value !== '' && $value !== []
        );
    }
}
