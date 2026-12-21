<?php

declare(strict_types=1);

namespace Platform\Core;

use RuntimeException;
use Throwable;

/**
 * Plain PHP templates.
 *
 * No template engine: PHP is one, the modules are small, and a second syntax to learn buys
 * nothing here. What the engine would have given us is escaping by default, so this class
 * does it instead — $data is escaped on the way in, and a template that genuinely needs
 * markup reaches for raw() and says so.
 *
 * Templates get $v (escaped strings) and $raw (the original values). A template never sees
 * the container or the database; a handler gathers the data and passes it.
 */
final class View
{
    /** @param list<string> $paths directories searched in order */
    public function __construct(private array $paths)
    {
    }

    public function addPath(string $path): void
    {
        // Prepended: a module's own override of a core template should win.
        array_unshift($this->paths, rtrim($path, '/'));
    }

    /** @param array<string,mixed> $data */
    public function render(string $template, array $data = []): string
    {
        $file = $this->find($template);
        $v = self::escape($data);
        $raw = $data;

        ob_start();
        try {
            // $v, $raw and anything in $data by name. Extraction is last so a key cannot
            // overwrite $v or $raw.
            extract($data, EXTR_SKIP);
            require $file;
        } catch (Throwable $e) {
            // Without this the half-rendered buffer leaks into the response after the error.
            ob_end_clean();
            throw $e;
        }

        return (string)ob_get_clean();
    }

    private function find(string $template): string
    {
        // A template name is a path, so a caller passing a request value could otherwise
        // reach ../../config.php.
        if (!preg_match('#^[A-Za-z0-9_/-]+$#', $template) || str_contains($template, '..')) {
            throw new RuntimeException("Unsafe template name: {$template}");
        }
        foreach ($this->paths as $path) {
            $file = $path . '/' . $template . '.php';
            if (is_file($file)) {
                return $file;
            }
        }
        throw new RuntimeException("Template not found: {$template}");
    }

    /**
     * Escape every string in a structure, however deep, leaving other types alone.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    private static function escape(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            if (is_string($value)) {
                $out[$key] = htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            } elseif (is_array($value)) {
                /** @var array<string,mixed> $value */
                $out[$key] = self::escape($value);
            } else {
                $out[$key] = $value;
            }
        }

        return $out;
    }
}
