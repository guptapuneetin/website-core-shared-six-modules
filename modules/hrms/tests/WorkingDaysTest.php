<?php

declare(strict_types=1);

namespace Platform\Hrms\Tests;

use Platform\Hrms\WorkingDays;

final class WorkingDaysTest extends TestCase
{
    public function testAFullWeekIsFiveDaysNotSeven(): void
    {
        // Monday 2026-01-05 to Sunday 2026-01-11. Counting 7 takes two days from someone's
        // balance that they never used.
        self::assertSame(500, $this->workingDays->between('2026-01-05', '2026-01-11'));
    }

    public function testASingleDay(): void
    {
        self::assertSame(100, $this->workingDays->between('2026-01-05', '2026-01-05'));
        self::assertSame(0, $this->workingDays->between('2026-01-10', '2026-01-10'), 'a Saturday');
    }

    public function testPublicHolidaysAreExcluded(): void
    {
        $this->db->insert('hr_holidays', ['on_date' => '2026-01-06', 'name' => 'A holiday', 'region' => '']);
        self::assertSame(400, $this->workingDays->between('2026-01-05', '2026-01-09'));
    }

    public function testARegionalHolidayOnlyAffectsThatRegion(): void
    {
        $this->db->insert('hr_holidays', ['on_date' => '2026-01-06', 'name' => 'State holiday', 'region' => 'TN']);

        $national = new WorkingDays($this->db, [6, 7], '');
        $regional = new WorkingDays($this->db, [6, 7], 'TN');
        self::assertSame(500, $national->between('2026-01-05', '2026-01-09'));
        self::assertSame(400, $regional->between('2026-01-05', '2026-01-09'));
    }

    public function testBackwardsRangeIsZeroNotNegative(): void
    {
        // A negative figure would quietly credit leave instead of deducting it.
        self::assertSame(0, $this->workingDays->between('2026-01-09', '2026-01-05'));
    }

    public function testAnImpossibleDateIsRejected(): void
    {
        // PHP's date parser accepts 2026-02-31 and rolls it into March.
        self::assertSame(0, $this->workingDays->between('2026-02-31', '2026-02-31'));
        self::assertSame(0, $this->workingDays->between('not-a-date', '2026-01-09'));
    }

    public function testTheWeekendIsConfigurable(): void
    {
        // Friday-Saturday weekends are normal in much of the Gulf; hard-coding Sat-Sun
        // makes the module wrong rather than merely unconfigured.
        $friSat = new WorkingDays($this->db, [5, 6]);
        self::assertSame(0, $friSat->between('2026-01-09', '2026-01-09'), 'Friday');
        self::assertSame(100, $friSat->between('2026-01-11', '2026-01-11'), 'Sunday');
    }

    public function testFormattingDays(): void
    {
        self::assertSame('1.5', WorkingDays::format(150));
        self::assertSame('20', WorkingDays::format(2000));
        self::assertSame('0.5', WorkingDays::format(50));
        self::assertSame('0', WorkingDays::format(0));
    }
}
