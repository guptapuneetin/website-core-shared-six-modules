<?php

declare(strict_types=1);

namespace Platform\Core;

use RuntimeException;

/**
 * Configuration from a PHP file, with environment variables able to override it.
 *
 * A PHP file rather than .env parsing, because a returned array needs no parser and cannot
 * be served as text if the web root is ever misconfigured. Environment variables still win
 * where they are set, which is what a managed host or a container expects.
 *
 * Nothing here is ever rendered. Secrets live in this file and in the environment, and the
 * only way they reach a page is if somebody writes them there.
 */
final class Config
{
    /** @param array<string,mixed> $values */
    private function __construct(private readonly array $values)
    {
    }

    public static function load(string $file): self
    {
        if (!is_file($file)) {
            throw new RuntimeException(
                "Configuration not found at {$file}. Copy config.example.php to config.php and fill it in."
            );
        }
        $values = require $file;
        if (!is_array($values)) {
            throw new RuntimeException('The configuration file must return an array.');
        }

        return new self($values);
    }

    /** @param array<string,mixed> $values */
    public static function fromArray(array $values): self
    {
        return new self($values);
    }

    /** Dot notation: $config->get('database.host'). Environment wins, as DATABASE_HOST. */
    public function get(string $key, mixed $default = null): mixed
    {
        $env = getenv(strtoupper(str_replace('.', '_', $key)));
        if ($env !== false && $env !== '') {
            return $env;
        }

        $value = $this->values;
        foreach (explode('.', $key) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return $default;
            }
            $value = $value[$part];
        }

        return $value;
    }

    /** @return array<string,mixed> */
    public function section(string $key): array
    {
        $v = $this->get($key, []);

        return is_array($v) ? $v : [];
    }

    public function require(string $key): mixed
    {
        $v = $this->get($key);
        if ($v === null || $v === '') {
            throw new RuntimeException("Required configuration missing: {$key}");
        }

        return $v;
    }
}
