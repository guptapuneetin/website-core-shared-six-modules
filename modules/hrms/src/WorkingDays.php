<?php

declare(strict_types=1);

namespace Platform\Hrms;

use DateTimeImmutable;
use Platform\Core\Database\Connection;

/**
 * Counting working days between two dates.
 *
 * This is the part of leave that is easy to get subtly wrong and expensive to discover: a
 * week off counted as 7 days instead of 5 takes two days from someone's balance that they
 * never used. Weekends and public holidays are excluded, and the weekend itself is
 * configurable because it is not Saturday-Sunday everywhere.
 *
 * Days are integers of hundredths, so a half day is 50 — no floating-point balances that
 * drift across a year of accruals.
 */
final class WorkingDays
{
    /** @param list<int> $weekendDays ISO weekday numbers: 6 = Saturday, 7 = Sunday */
    public function __construct(
        private readonly Connection $db,
        private readonly array $weekendDays = [6, 7],
        private readonly string $region = '',
    ) {
    }

    /**
     * Working days between two dates inclusive, in hundredths.
     *
     * Returns 0 when the range is backwards rather than a negative figure: a backwards range
     * is a form error, and a negative deduction would quietly credit leave.
     */
    public function between(string $startsOn, string $endsOn): int
    {
        $start = self::date($startsOn);
        $end = self::date($endsOn);
        if ($start === null || $end === null || $end < $start) {
            return 0;
        }

        $holidays = $this->holidays($startsOn, $endsOn);
        $days = 0;
        for ($d = $start; $d <= $end; $d = $d->modify('+1 day')) {
            if ($this->isWorkingDay($d, $holidays)) {
                $days += 100;
            }
        }

        return $days;
    }

    public function isWorkingDate(string $date): bool
    {
        $d = self::date($date);

        return $d !== null && $this->isWorkingDay($d, $this->holidays($date, $date));
    }

    /** @param array<string,true> $holidays */
    private function isWorkingDay(DateTimeImmutable $day, array $holidays): bool
    {
        if (in_array((int)$day->format('N'), $this->weekendDays, true)) {
            return false;
        }

        return !isset($holidays[$day->format('Y-m-d')]);
    }

    /**
     * Holidays in a range, as a lookup.
     *
     * Fetched once per calculation rather than queried per day: a month's leave would
     * otherwise be thirty queries, and the set is small enough to hold.
     *
     * @return array<string,true>
     */
    private function holidays(string $from, string $to): array
    {
        $rows = $this->db->all(
            "SELECT on_date FROM hr_holidays
             WHERE on_date BETWEEN ? AND ? AND (region = '' OR region = ?)",
            [substr($from, 0, 10), substr($to, 0, 10), $this->region]
        );
        $out = [];
        foreach ($rows as $row) {
            $out[(string)$row['on_date']] = true;
        }

        return $out;
    }

    private static function date(string $value): ?DateTimeImmutable
    {
        $value = substr(trim($value), 0, 10);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        // createFromFormat accepts 2026-02-31 and rolls it to March; comparing the
        // round-trip is the only way to reject a date that does not exist.
        return $d !== false && $d->format('Y-m-d') === $value ? $d : null;
    }

    /** Days in hundredths as a readable figure: 150 → "1.5". */
    public static function format(int $daysX100): string
    {
        return rtrim(rtrim(number_format($daysX100 / 100, 2, '.', ''), '0'), '.') ?: '0';
    }
}
