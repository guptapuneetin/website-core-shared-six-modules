<?php

declare(strict_types=1);

/**
 * Copy this to config.php and fill it in. config.php is ignored by git and must never be
 * served: keep it outside the web root, or deny it in the server configuration.
 *
 * Any value here can be overridden by an environment variable named after its dotted key in
 * upper case — DATABASE_HOST, MAIL_FROM_ADDRESS — which is how a container or a managed
 * host supplies secrets without a file.
 */

return [
    'app' => [
        'name' => 'Platform',
        'url'  => 'https://example.com',

        // 'production' or 'development'. Development shows errors on the page; production
        // must not, because a stack trace names file paths and sometimes values.
        'env'  => 'production',
    ],

    'database' => [
        // 'sqlite' needs no server and suits a single-site install.
        'driver'   => 'sqlite',
        'database' => __DIR__ . '/var/platform.sqlite',

        // For MySQL, use:
        // 'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 3306,
        // 'database' => 'platform', 'username' => '', 'password' => '',
    ],

    'mail' => [
        // This must be a mailbox that exists. Mail from an address with no mailbox has its
        // replies and bounces rejected, so the sender looks contactable and is not.
        'from_address' => 'no-reply@example.com',
        'from_name'    => 'Platform',

        // TRUE ON EVERY COPY THAT IS NOT THE LIVE SITE. A staging install with a copy of
        // the live database will otherwise mail real customers the moment anything fires a
        // notification. Set it before the new copy is first opened in a browser.
        'suppress'     => false,
    ],

    'view' => [
        'paths' => [__DIR__ . '/views'],
    ],

    'security' => [
        // Only addresses listed here are believed when they send X-Forwarded-For. Leave it
        // empty when there is no reverse proxy: an unverified header is a value the client
        // chooses, and trusting it defeats per-IP throttling.
        'trusted_proxies' => [],
    ],
];
