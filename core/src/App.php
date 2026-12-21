<?php

declare(strict_types=1);

namespace Platform\Core;

use Platform\Core\Auth\Auth;
use Platform\Core\Database\Connection;
use Platform\Core\Database\Migrator;
use Platform\Core\Support\Clock;
use Platform\Core\Support\Logger;
use Platform\Core\View;

/**
 * Wires the core together and hands the pieces to a module.
 *
 * Built lazily: a module that only renders a page should not open a database connection to
 * do it. Each getter builds its service once and keeps it.
 *
 * This is not a general dependency-injection container — there is no autowiring and no
 * service definitions to configure. It is the list of things the core provides, which is
 * short enough to read in one screen and therefore honest about what a module depends on.
 */
final class App
{
    private ?Connection $db = null;
    private ?Auth $auth = null;
    private ?Settings $settings = null;
    private ?Mailer $mailer = null;
    private ?Logger $logger = null;
    private ?View $view = null;

    public function __construct(
        public readonly Config $config,
        public readonly Clock $clock = new Clock(),
    ) {
    }

    public static function boot(string $configFile, ?Clock $clock = null): self
    {
        return new self(Config::load($configFile), $clock ?? new Clock());
    }

    public function db(): Connection
    {
        return $this->db ??= Connection::open($this->config->section('database'));
    }

    public function auth(): Auth
    {
        return $this->auth ??= new Auth($this->db(), $this->clock);
    }

    public function settings(): Settings
    {
        return $this->settings ??= new Settings($this->db());
    }

    public function mailer(): Mailer
    {
        return $this->mailer ??= Mailer::fromConfig($this->db(), $this->config->section('mail'), $this->clock);
    }

    public function logger(): Logger
    {
        return $this->logger ??= new Logger($this->db(), $this->clock);
    }

    public function view(): View
    {
        if ($this->view === null) {
            $paths = $this->config->get('view.paths', []);
            $this->view = new View(is_array($paths) ? array_values(array_map('strval', $paths)) : []);
        }

        return $this->view;
    }

    public function migrator(): Migrator
    {
        return new Migrator($this->db());
    }

    /**
     * Apply a module's migrations.
     *
     * Called from the install or deploy step, not from a page: on a shared host two
     * simultaneous requests would otherwise try to migrate at once, and the schema is not
     * something to change while visitors are mid-request.
     *
     * @return list<string>
     */
    public function migrate(string $module, string $dir): array
    {
        return $this->migrator()->migrate($module, $dir);
    }

    /** The core's own migrations directory. */
    public static function coreMigrations(): string
    {
        return dirname(__DIR__) . '/migrations';
    }

    public function isProduction(): bool
    {
        return (string)$this->config->get('app.env', 'production') === 'production';
    }

    public function url(string $path = ''): string
    {
        return rtrim((string)$this->config->get('app.url', ''), '/') . '/' . ltrim($path, '/');
    }
}
