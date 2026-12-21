<?php

declare(strict_types=1);

namespace Platform\Hrms\Tests;

final class EmployeesTest extends TestCase
{
    public function testCreateAssignsAnEmployeeNumber(): void
    {
        [$id, $errors] = $this->employees->create(['name' => 'Priya Nair', 'joined_on' => '2024-04-01']);
        self::assertSame([], $errors);
        self::assertSame('EMP-0001', $this->employees->find((int)$id)['employee_no']);

        [$second] = $this->employees->create(['name' => 'Ravi Shah', 'joined_on' => '2024-05-01']);
        self::assertSame('EMP-0002', $this->employees->find((int)$second)['employee_no']);
    }

    public function testAJoiningDateIsRequiredAndMustBeADate(): void
    {
        [$id, $errors] = $this->employees->create(['name' => 'Priya Nair']);
        self::assertNull($id);
        self::assertArrayHasKey('joined_on', $errors);

        [$id2, $errors2] = $this->employees->create(['name' => 'Priya', 'joined_on' => 'last April']);
        self::assertNull($id2);
        self::assertArrayHasKey('joined_on', $errors2);
    }

    public function testADuplicateEmployeeNumberIsRefused(): void
    {
        $this->employees->create(['name' => 'Priya', 'joined_on' => '2024-04-01', 'employee_no' => 'GL-7']);
        [$id, $errors] = $this->employees->create(['name' => 'Ravi', 'joined_on' => '2024-04-01', 'employee_no' => 'GL-7']);
        self::assertNull($id);
        self::assertArrayHasKey('employee_no', $errors);
    }

    public function testNobodyCanReportToThemselves(): void
    {
        $id = $this->employee();
        self::assertArrayHasKey('manager_id', $this->employees->setManager($id, $id));
    }

    public function testACircularReportingLineIsRefused(): void
    {
        $a = $this->employee('A');
        $b = $this->employee('B', $a);
        $c = $this->employee('C', $b);

        // A → B → C already; making A report to C closes the loop, and every traversal of
        // the hierarchy would then run forever.
        $errors = $this->employees->setManager($a, $c);
        self::assertArrayHasKey('manager_id', $errors);
        self::assertNull($this->employees->find($a)['manager_id']);
    }

    public function testAValidReportingChangeIsAccepted(): void
    {
        $manager = $this->employee('Manager');
        $person = $this->employee('Person');
        self::assertSame([], $this->employees->setManager($person, $manager));
        self::assertSame($manager, (int)$this->employees->find($person)['manager_id']);

        self::assertSame([], $this->employees->setManager($person, null));
        self::assertNull($this->employees->find($person)['manager_id']);
    }

    public function testALeaverKeepsTheirRecord(): void
    {
        $id = $this->employee();
        self::assertSame([], $this->employees->markLeft($id, '2026-03-31'));

        $employee = $this->employees->find($id);
        // Payroll, appraisals and statutory reporting all depend on this record.
        self::assertNotNull($employee);
        self::assertSame('left', $employee['status']);
        self::assertSame('2026-03-31', $employee['left_on']);
        self::assertCount(0, $this->employees->active());
    }

    public function testAleaversTeamIsReassignedRatherThanLeftPointingAtThem(): void
    {
        $manager = $this->employee('Manager');
        $replacement = $this->employee('Replacement');
        $report = $this->employee('Report', $manager);

        $this->employees->markLeft($manager, '2026-03-31', $replacement);

        self::assertSame($replacement, (int)$this->employees->find($report)['manager_id']);
        self::assertCount(1, $this->employees->reportsTo($replacement));
    }

    public function testALeavingDateBeforeTheJoiningDateIsRefused(): void
    {
        $id = $this->employee();
        self::assertArrayHasKey('left_on', $this->employees->markLeft($id, '2020-01-01'));
        self::assertSame('active', $this->employees->find($id)['status']);
    }

    public function testActiveListAndHeadcount(): void
    {
        $this->employees->create(['name' => 'A', 'joined_on' => '2024-01-01', 'department' => 'Laboratory']);
        $this->employees->create(['name' => 'B', 'joined_on' => '2024-01-01', 'department' => 'Laboratory']);
        $this->employees->create(['name' => 'C', 'joined_on' => '2024-01-01', 'department' => 'Sales']);
        [$leaver] = $this->employees->create(['name' => 'D', 'joined_on' => '2024-01-01', 'department' => 'Sales']);
        $this->employees->markLeft((int)$leaver, '2025-01-01');

        self::assertCount(3, $this->employees->active());
        self::assertCount(2, $this->employees->active('Laboratory'));
        // Headcount counts people who are here, which is the only figure anyone plans with.
        self::assertSame(['Laboratory' => 2, 'Sales' => 1], $this->employees->headcountByDepartment());
    }

    public function testEmployeesWithNoDepartmentAreReportedAsUnassignedNotBlank(): void
    {
        $this->employees->create(['name' => 'A', 'joined_on' => '2024-01-01']);
        self::assertArrayHasKey('Unassigned', $this->employees->headcountByDepartment());
    }

    public function testAnUnknownEmploymentTypeFallsBackRatherThanBeingStored(): void
    {
        [$id] = $this->employees->create([
            'name' => 'A', 'joined_on' => '2024-01-01', 'employment_type' => 'freelance-ish',
        ]);
        self::assertSame('permanent', $this->employees->find((int)$id)['employment_type']);
    }

    public function testFindByUserLinksAnAccountToItsEmployeeRecord(): void
    {
        $userId = (int)$this->app->auth()->register('priya@example.com', 'correct horse battery', 'Priya Nair');
        $this->employees->create(['name' => 'Priya Nair', 'joined_on' => '2024-04-01', 'user_id' => $userId]);
        self::assertSame('Priya Nair', $this->employees->findByUser($userId)['name']);
    }

    public function testDeletingAnEmployeeCascadesToTheirLeaveRecords(): void
    {
        $employeeId = $this->employee();
        $typeId = $this->annualLeave();
        $this->leave->request([
            'employee_id' => $employeeId, 'leave_type_id' => $typeId,
            'starts_on' => '2026-01-05', 'ends_on' => '2026-01-05',
        ]);

        // Deletion is not the sanctioned route (markLeft is), but if a record created in
        // error is removed, it must not leave orphaned leave rows behind.
        $this->db->delete('hr_employees', ['id' => $employeeId]);
        self::assertSame(0, (int)$this->db->value('SELECT COUNT(*) FROM hr_leave_requests'));
    }
}
