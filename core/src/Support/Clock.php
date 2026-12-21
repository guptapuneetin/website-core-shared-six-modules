<?php

declare(strict_types=1);

namespace Platform\Core\Support;

/**
 * The current time, as a UTC string the database can sort as text.
 *
 * A class rather than a call to date() so tests can freeze it. Everything stored is UTC:
 * a platform sold to clients in several countries cannot keep timestamps in whichever
 * zone the server happens to be set to, and converting on display is cheap while
 * recovering an unknown offset later is not.
 */
class Clock
{
    public function __construct(private readonly ?int $fixed = null)
    {
    }

    /** ISO-8601 UTC, optionally offset by seconds. Sorts correctly as a string. */
    public function now(int $offsetSeconds = 0): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', ($this->fixed ?? time()) + $offsetSeconds);
    }

    public function today(): string
    {
        return gmdate('Y-m-d', $this->fixed ?? time());
    }

    public function timestamp(): int
    {
        return $this->fixed ?? time();
    }
}
