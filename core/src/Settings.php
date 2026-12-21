<?php

declare(strict_types=1);

namespace Platform\Core;

use Platform\Core\Database\Connection;

/**
 * Settings an administrator can change at runtime, as opposed to Config, which is set at
 * install time by whoever controls the files.
 *
 * The split matters: database credentials belong in Config, where a web user cannot reach
 * them; a company name or an invoice prefix belongs here, where an administrator can edit
 * it without touching a file. Nothing secret goes in this table, because anything an admin
 * screen can display is one template mistake away from being public.
 */
final class Settings
{
    /** @var array<string,string>|null */
    private ?array $cache = null;

    public function __construct(private readonly Connection $db)
    {
    }

    public function get(string $key, string $default = ''): string
    {
        $this->load();

        return $this->cache[$key] ?? $default;
    }

    public function has(string $key): bool
    {
        $this->load();

        return isset($this->cache[$key]);
    }

    public function set(string $key, string $value): void
    {
        $this->load();
        if (isset($this->cache[$key])) {
            $this->db->update('settings', ['value' => $value], ['key_name' => $key]);
        } else {
            $this->db->insert('settings', ['key_name' => $key, 'value' => $value]);
        }
        $this->cache[$key] = $value;
    }

    /** @param array<string,string> $values */
    public function setMany(array $values): void
    {
        $this->db->transaction(function () use ($values): void {
            foreach ($values as $k => $v) {
                $this->set($k, $v);
            }
        });
    }

    /** @return array<string,string> */
    public function all(): array
    {
        $this->load();

        return $this->cache ?? [];
    }

    public function forgetCache(): void
    {
        $this->cache = null;
    }

    private function load(): void
    {
        if ($this->cache !== null) {
            return;
        }
        $this->cache = [];
        foreach ($this->db->all('SELECT key_name, value FROM settings') as $row) {
            $this->cache[(string)$row['key_name']] = (string)$row['value'];
        }
    }
}
