<?php

declare(strict_types=1);

namespace Platform\ResumeBuilder;

/**
 * A resume as a structured value, normalised from whatever a form or a parser produced.
 *
 * The normalisation is the point. Input arrives from a typed form, an uploaded file, or an
 * import, each with its own idea of field names and shapes, and every consumer downstream —
 * the scorer, the renderer, the save — would otherwise have to guess. One shape in, one
 * shape out.
 */
final class Resume
{
    public const SECTIONS = ['contact', 'summary', 'experience', 'education', 'skills',
                             'projects', 'certifications', 'publications', 'languages'];

    /** @param array<string,mixed> $data */
    private function __construct(public readonly array $data)
    {
    }

    /** @param array<string,mixed> $input */
    public static function fromArray(array $input): self
    {
        return new self([
            'contact'        => self::contact($input['contact'] ?? []),
            'summary'        => self::text($input['summary'] ?? '', 2000),
            'experience'     => self::experience($input['experience'] ?? []),
            'education'      => self::education($input['education'] ?? []),
            'skills'         => self::stringList($input['skills'] ?? [], 60),
            'projects'       => self::projects($input['projects'] ?? []),
            'certifications' => self::stringList($input['certifications'] ?? [], 40),
            'publications'   => self::stringList($input['publications'] ?? [], 40, 400),
            'languages'      => self::stringList($input['languages'] ?? [], 20),
        ]);
    }

    public static function fromJson(string $json): self
    {
        $decoded = json_decode($json, true);

        return self::fromArray(is_array($decoded) ? $decoded : []);
    }

    public function toJson(): string
    {
        return (string)json_encode($this->data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @return array<string,mixed> */
    public function section(string $name): array
    {
        $value = $this->data[$name] ?? [];

        return is_array($value) ? $value : [];
    }

    public function name(): string
    {
        return (string)($this->data['contact']['name'] ?? '');
    }

    public function email(): string
    {
        return (string)($this->data['contact']['email'] ?? '');
    }

    /** A title for the saved record, taken from the resume rather than asked for again. */
    public function suggestedTitle(): string
    {
        $role = (string)($this->data['experience'][0]['title'] ?? '');
        $name = $this->name();
        if ($role !== '' && $name !== '') {
            return mb_substr("{$name} — {$role}", 0, 191);
        }

        return mb_substr($name !== '' ? $name : 'Untitled resume', 0, 191);
    }

    /** @param mixed $input @return array<string,string> */
    private static function contact(mixed $input): array
    {
        $input = is_array($input) ? $input : [];
        $url = self::text($input['website'] ?? $input['url'] ?? '', 255);

        return [
            'name'     => self::text($input['name'] ?? $input['full_name'] ?? '', 191),
            'email'    => mb_strtolower(self::text($input['email'] ?? '', 191)),
            'phone'    => self::text($input['phone'] ?? $input['mobile'] ?? '', 48),
            'location' => self::text($input['location'] ?? $input['city'] ?? '', 128),
            // Only http(s): a javascript: link in a CV becomes a click-through XSS on
            // whatever page renders it.
            'website'  => preg_match('#^https?://#i', $url) && filter_var($url, FILTER_VALIDATE_URL) ? $url : '',
        ];
    }

    /** @param mixed $input @return list<array<string,mixed>> */
    private static function experience(mixed $input): array
    {
        $out = [];
        foreach (is_array($input) ? $input : [] as $role) {
            if (!is_array($role)) {
                continue;
            }
            $title = self::text($role['title'] ?? $role['role'] ?? '', 191);
            $employer = self::text($role['employer'] ?? $role['company'] ?? $role['organisation'] ?? '', 191);
            if ($title === '' && $employer === '') {
                continue;
            }
            $out[] = [
                'title'      => $title,
                'employer'   => $employer,
                'location'   => self::text($role['location'] ?? '', 128),
                'started_on' => self::monthish($role['started_on'] ?? $role['from'] ?? ''),
                'ended_on'   => self::monthish($role['ended_on'] ?? $role['to'] ?? ''),
                'current'    => !empty($role['current']),
                'bullets'    => self::stringList($role['bullets'] ?? $role['achievements'] ?? [], 12, 500),
            ];
            if (count($out) >= 20) {
                break;
            }
        }

        return $out;
    }

    /** @param mixed $input @return list<array<string,mixed>> */
    private static function education(mixed $input): array
    {
        $out = [];
        foreach (is_array($input) ? $input : [] as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $qualification = self::text($entry['qualification'] ?? $entry['degree'] ?? '', 191);
            $institution = self::text($entry['institution'] ?? $entry['school'] ?? $entry['university'] ?? '', 191);
            if ($qualification === '' && $institution === '') {
                continue;
            }
            $out[] = [
                'qualification' => $qualification,
                'institution'   => $institution,
                'field'         => self::text($entry['field'] ?? $entry['subject'] ?? '', 191),
                'started_on'    => self::monthish($entry['started_on'] ?? $entry['from'] ?? ''),
                'ended_on'      => self::monthish($entry['ended_on'] ?? $entry['to'] ?? ''),
                'result'        => self::text($entry['result'] ?? $entry['grade'] ?? '', 64),
            ];
            if (count($out) >= 12) {
                break;
            }
        }

        return $out;
    }

    /** @param mixed $input @return list<array<string,mixed>> */
    private static function projects(mixed $input): array
    {
        $out = [];
        foreach (is_array($input) ? $input : [] as $project) {
            if (!is_array($project)) {
                continue;
            }
            $name = self::text($project['name'] ?? $project['title'] ?? '', 191);
            if ($name === '') {
                continue;
            }
            $out[] = [
                'name'        => $name,
                'description' => self::text($project['description'] ?? '', 1000),
                'techniques'  => self::stringList($project['techniques'] ?? $project['tools'] ?? [], 20),
            ];
            if (count($out) >= 15) {
                break;
            }
        }

        return $out;
    }

    /** @param mixed $input @return list<string> */
    private static function stringList(mixed $input, int $maxItems, int $maxLength = 191): array
    {
        if (is_string($input)) {
            // A form may post skills as one comma-separated field; a parser as a list.
            $input = array_map('trim', explode(',', $input));
        }
        $out = [];
        foreach (is_array($input) ? $input : [] as $value) {
            if (!is_scalar($value)) {
                continue;
            }
            $value = self::text((string)$value, $maxLength);
            if ($value !== '' && !in_array($value, $out, true)) {
                $out[] = $value;
            }
            if (count($out) >= $maxItems) {
                break;
            }
        }

        return $out;
    }

    private static function text(mixed $value, int $max): string
    {
        $value = is_scalar($value) ? (string)$value : '';
        // Tags are stripped here, at the boundary, rather than trusted to every renderer.
        $value = trim((string)preg_replace('/\s+/u', ' ', strip_tags($value)));

        return mb_substr($value, 0, $max);
    }

    /**
     * A date as YYYY-MM, YYYY, or '' — the granularity people actually write on a CV.
     *
     * Storing a full date would invent a day nobody supplied, and then show it back to them.
     */
    private static function monthish(mixed $value): string
    {
        $value = trim((string)(is_scalar($value) ? $value : ''));
        if (preg_match('/^(\d{4})-(\d{2})/', $value, $m)) {
            return $m[1] . '-' . $m[2];
        }
        if (preg_match('/^(19|20)\d{2}$/', $value)) {
            return $value;
        }

        return '';
    }
}
