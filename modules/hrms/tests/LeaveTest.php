<?php

declare(strict_types=1);

namespace Platform\Hrms\Tests;

final class LeaveTest extends TestCase
{
    public function testRequestAndApproveDeductsTheBalance(): void
    {
        $employeeId = $this->employee();
        $typeId = $this->annualLeave(20);

        [$requestId, $errors] = $this->leave->request([
            'employee_id' => $employeeId, 'leave_type_id' => $typeId,
            'starts_on' => '2026-01-05', 'ends_on' => '2026-01-09',
        ]);
        self::assertSame([], $errors);
        self::assertSame(500, (int)$this->leave->find((int)$requestId)['days_x100']);

        // Not deducted yet: a rejected request must not cost somebody a day.
        self::assertSame(2000, $this->leave->balances($employeeId, 2026)[0]['remaining_x100']);

        self::assertSame([], $this->leave->approve((int)$requestId, 1));
        self::assertSame(1500, $this->leave->balances($employeeId, 2026)[0]['remaining_x100']);
    }

    public function testApprovalIsRefusedWhenTheBalanceIsShort(): void
    {
        $employeeId = $this->employee();
        $typeId = $this->annualLeave(2);

        [$requestId] = $this->leave->request([
            'employee_id' => $employeeId, 'leave_type_id' => $typeId,
            'starts_on' => '2026-01-05', 'ends_on' => '2026-01-09',
        ]);
        $errors = $this->leave->approve((int)$requestId);

        self::assertArrayHasKey('days', $errors);
        self::assertStringContainsString('2 day', $errors['days']);
        self::assertSame('pending', $this->leave->find((int)$requestId)['status']);
        // The balance is untouched by a refused approval.
        self::assertSame(200, $this->leave->balances($employeeId, 2026)[0]['remaining_x100']);
    }

    public function testOverlappingRequestsAreRefused(): void
    {
        $employeeId = $this->employee();
        $typeId = $this->annualLeave();

        $this->leave->request([
            'employee_id' => $employeeId, 'leave_type_id' => $typeId,
            'starts_on' => '2026-01-05', 'ends_on' => '2026-01-09',
        ]);
        // Two approved requests for one day deduct twice for one absence, and the error
        // surfaces later as an unexplained missing day.
        [$id, $errors] = $this->leave->request([
            'employee_id' => $employeeId, 'leave_type_id' => $typeId,
            'starts_on' => '2026-01-07', 'ends_on' => '2026-01-12',
        ]);
        self::assertNull($id);
        self::assertArrayHasKey('starts_on', $errors);
    }

    public function testACancelledRequestNoLongerBlocksTheDates(): void
    {
        $employeeId = $this->employee();
        $typeId = $this->annualLeave();
        [$first] = $this->leave->request([
            'employee_id' => $employeeId, 'leave_type_id' => $typeId,
            'starts_on' => '2026-01-05', 'ends_on' => '2026-01-09',
        ]);
        $this->leave->cancel((int)$first);

        [$second, $errors] = $this->leave->request([
            'employee_id' => $employeeId, 'leave_type_id' => $typeId,
            'starts_on' => '2026-01-05', 'ends_on' => '2026-01-09',
        ]);
        self::assertSame([], $errors);
        self::assertNotNull($second);
    }

    public function testCancellingAnApprovedRequestCreditsTheBalanceBack(): void
    {
        $employeeId = $this->employee();
        $typeId = $this->annualLeave(20);
        [$requestId] = $this->leave->request([
            'employee_id' => $employeeId, 'leave_type_id' => $typeId,
            'starts_on' => '2026-01-05', 'ends_on' => '2026-01-09',
        ]);
        $this->leave->approve((int)$requestId);
        self::assertSame(1500, $this->leave->balances($employeeId, 2026)[0]['remaining_x100']);

        // Cancelling is the only way to undo an approval, precisely because the deduction
        // has to be reversed and a caller left to do it will sometimes forget.
        self::assertSame([], $this->leave->cancel((int)$requestId));
        self::assertSame(2000, $this->leave->balances($employeeId, 2026)[0]['remaining_x100']);
    }

    public function testADecidedRequestCannotBeDecidedAgain(): void
    {
        $employeeId = $this->employee();
        $typeId = $this->annualLeave();
        [$requestId] = $this->leave->request([
            'employee_id' => $employeeId, 'leave_type_id' => $typeId,
            'starts_on' => '2026-01-05', 'ends_on' => '2026-01-05',
        ]);
        $this->leave->approve((int)$requestId);

        self::assertArrayHasKey('status', $this->leave->approve((int)$requestId));
        self::assertArrayHasKey('status', $this->leave->reject((int)$requestId, 1, 'No'));
        // The balance was deducted exactly once.
        self::assertSame(1900, $this->leave->balances($employeeId, 2026)[0]['remaining_x100']);
    }

    public function testRejectionNeedsAReason(): void
    {
        $employeeId = $this->employee();
        $typeId = $this->annualLeave();
        [$requestId] = $this->leave->request([
            'employee_id' => $employeeId, 'leave_type_id' => $typeId,
            'starts_on' => '2026-01-05', 'ends_on' => '2026-01-05',
        ]);

        // A rejection with no reason is one the employee has to come and ask about.
        self::assertArrayHasKey('decision_note', $this->leave->reject((int)$requestId, 1));
        self::assertSame([], $this->leave->reject((int)$requestId, 1, 'Cover is already thin that week'));
        self::assertSame('rejected', $this->leave->find((int)$requestId)['status']);
    }

    public function testARejectedRequestNeverTouchesTheBalance(): void
    {
        $employeeId = $this->employee();
        $typeId = $this->annualLeave(20);
        [$requestId] = $this->leave->request([
            'employee_id' => $employeeId, 'leave_type_id' => $typeId,
            'starts_on' => '2026-01-05', 'ends_on' => '2026-01-09',
        ]);
        $this->leave->reject((int)$requestId, 1, 'Cover is thin');
        self::assertSame(2000, $this->leave->balances($employeeId, 2026)[0]['remaining_x100']);
    }

    public function testHalfDay(): void
    {
        $employeeId = $this->employee();
        $typeId = $this->annualLeave();
        [$requestId, $errors] = $this->leave->request([
            'employee_id' => $employeeId, 'leave_type_id' => $typeId,
            'starts_on' => '2026-01-05', 'ends_on' => '2026-01-05', 'half_day' => 'morning',
        ]);
        self::assertSame([], $errors);
        self::assertSame(50, (int)$this->leave->find((int)$requestId)['days_x100']);

        $this->leave->approve((int)$requestId);
        self::assertSame(1950, $this->leave->balances($employeeId, 2026)[0]['remaining_x100']);
    }

    public function testAHalfDayCannotSpanARange(): void
    {
        $employeeId = $this->employee();
        $typeId = $this->annualLeave();
        [$id, $errors] = $this->leave->request([
            'employee_id' => $employeeId, 'leave_type_id' => $typeId,
            'starts_on' => '2026-01-05', 'ends_on' => '2026-01-09', 'half_day' => 'morning',
        ]);
        self::assertNull($id);
        self::assertArrayHasKey('half_day', $errors);
    }

    public function testARangeOfOnlyWeekendsIsRefused(): void
    {
        $employeeId = $this->employee();
        $typeId = $this->annualLeave();
        [$id, $errors] = $this->leave->request([
            'employee_id' => $employeeId, 'leave_type_id' => $typeId,
            'starts_on' => '2026-01-10', 'ends_on' => '2026-01-11',
        ]);
        // Nothing to approve, and deducting zero days would be a meaningless record.
        self::assertNull($id);
        self::assertArrayHasKey('starts_on', $errors);
    }

    public function testSomeLeaveTypesRequireAReason(): void
    {
        $employeeId = $this->employee();
        $typeId = $this->annualLeave(10, 1);

        [$id, $errors] = $this->leave->request([
            'employee_id' => $employeeId, 'leave_type_id' => $typeId,
            'starts_on' => '2026-01-05', 'ends_on' => '2026-01-05',
        ]);
        self::assertNull($id);
        self::assertArrayHasKey('reason', $errors);

        [$ok] = $this->leave->request([
            'employee_id' => $employeeId, 'leave_type_id' => $typeId,
            'starts_on' => '2026-01-05', 'ends_on' => '2026-01-05', 'reason' => 'Medical appointment',
        ]);
        self::assertNotNull($ok);
    }

    public function testABalanceWithNoRowYetShowsTheEntitlementNotZero(): void
    {
        $employeeId = $this->employee();
        $this->annualLeave(20);
        // A blank reads as "no leave", which is not what an unused allowance means.
        self::assertSame(2000, $this->leave->balances($employeeId, 2026)[0]['remaining_x100']);
    }

    public function testCarriedForwardDaysCountTowardsTheBalance(): void
    {
        $employeeId = $this->employee();
        $typeId = $this->annualLeave(20);
        $this->leave->setEntitlement($employeeId, $typeId, 2026, 2000, 500);
        self::assertSame(2500, $this->leave->balances($employeeId, 2026)[0]['remaining_x100']);
    }

    public function testLeaveForAnInactiveEmployeeIsRefused(): void
    {
        $employeeId = $this->employee();
        $typeId = $this->annualLeave();
        $this->employees->markLeft($employeeId, '2025-12-31');

        [$id, $errors] = $this->leave->request([
            'employee_id' => $employeeId, 'leave_type_id' => $typeId,
            'starts_on' => '2026-01-05', 'ends_on' => '2026-01-05',
        ]);
        self::assertNull($id);
        self::assertArrayHasKey('employee_id', $errors);
    }

    public function testPendingCanBeFilteredToOneManagersTeam(): void
    {
        $managerId = $this->employee('Rajiv Menon');
        $mine = $this->employee('Priya Nair', $managerId);
        $theirs = $this->employee('Ravi Shah');
        $typeId = $this->annualLeave();

        foreach ([$mine, $theirs] as $who) {
            $this->leave->request([
                'employee_id' => $who, 'leave_type_id' => $typeId,
                'starts_on' => '2026-01-05', 'ends_on' => '2026-01-05',
            ]);
        }

        self::assertCount(2, $this->leave->pending());
        $forManager = $this->leave->pending($managerId);
        self::assertCount(1, $forManager);
        self::assertSame('Priya Nair', $forManager[0]['employee_name']);
    }

    public function testAwayOnShowsWhoIsOutOnADate(): void
    {
        $employeeId = $this->employee();
        $typeId = $this->annualLeave();
        [$requestId] = $this->leave->request([
            'employee_id' => $employeeId, 'leave_type_id' => $typeId,
            'starts_on' => '2026-01-05', 'ends_on' => '2026-01-09',
        ]);

        // Only approved leave counts — a pending request is not an absence yet.
        self::assertCount(0, $this->leave->awayOn('2026-01-07'));
        $this->leave->approve((int)$requestId);
        self::assertCount(1, $this->leave->awayOn('2026-01-07'));
        self::assertCount(0, $this->leave->awayOn('2026-01-12'));
    }

    public function testHolidaysInsideALeaveRangeAreNotDeducted(): void
    {
        $this->db->insert('hr_holidays', ['on_date' => '2026-01-07', 'name' => 'A holiday', 'region' => '']);
        $employeeId = $this->employee();
        $typeId = $this->annualLeave();

        [$requestId] = $this->leave->request([
            'employee_id' => $employeeId, 'leave_type_id' => $typeId,
            'starts_on' => '2026-01-05', 'ends_on' => '2026-01-09',
        ]);
        // Nobody spends annual leave on a public holiday.
        self::assertSame(400, (int)$this->leave->find((int)$requestId)['days_x100']);
    }
}
