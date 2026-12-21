<?php

declare(strict_types=1);

namespace Platform\Hrms;

use Platform\Core\Auth\Auth;
use Platform\Core\Database\Connection;
use Platform\Core\Support\Clock;

/**
 * The employee register.
 *
 * An employee is never deleted. A leaver's record carries the history payroll, appraisals and
 * statutory reporting all depend on, and "they left, so remove them" is how a company loses
 * the evidence it needs two years later. `markLeft()` sets a leaving date and takes them out
 * of the active lists.
 *
 * A reporting line cannot be circular, because a loop makes every traversal of the hierarchy
 * — an approval chain, an org chart, a report roll-up — run forever.
 */
final class Employees
{
    public const STATUSES = ['active', 'left', 'suspended'];
    public const TYPES = ['permanent', 'contract', 'intern', 'consultant', 'part-time'];

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock = new Clock(),
    ) {
    }

    /**
     * @param array<string,mixed> $data
     * @return array{0:int|null,1:array<string,string>}
     */
    public function create(array $data): array
    {
        $errors = [];
        $name = trim((string)($data['name'] ?? ''));
        $joinedOn = substr(trim((string)($data['joined_on'] ?? '')), 0, 10);
        $email = Auth::normaliseEmail((string)($data['email'] ?? ''));
        $employeeNo = trim((string)($data['employee_no'] ?? ''));

        if ($name === '') {
            $errors['name'] = 'A name is required.';
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $joinedOn)) {
            $errors['joined_on'] = 'Give a joining date as YYYY-MM-DD.';
        }
        if ($email !== '' && !Auth::isEmail($email)) {
            $errors['email'] = 'That does not look like an e-mail address.';
        }
        if ($employeeNo !== '' && $this->findByNumber($employeeNo) !== null) {
            $errors['employee_no'] = 'That employee number is already in use.';
        }
        if ($errors !== []) {
            return [null, $errors];
        }

        $managerId = isset($data['manager_id']) && (int)$data['manager_id'] > 0 ? (int)$data['manager_id'] : null;
        $id = $this->db->insert('hr_employees', [
            'user_id'         => isset($data['user_id']) ? (int)$data['user_id'] : null,
            'employee_no'     => $employeeNo !== '' ? $employeeNo : $this->nextNumber(),
            'name'            => $name,
            'email'           => $email,
            'phone'           => trim((string)($data['phone'] ?? '')),
            'job_title'       => trim((string)($data['job_title'] ?? '')),
            'department'      => trim((string)($data['department'] ?? '')),
            'manager_id'      => $managerId,
            'employment_type' => in_array($data['employment_type'] ?? '', self::TYPES, true)
                ? (string)$data['employment_type'] : 'permanent',
            'joined_on'       => $joinedOn,
            'status'          => 'active',
            'created_at'      => $this->clock->now(),
            'updated_at'      => $this->clock->now(),
        ]);

        return [$id, []];
    }

    /**
     * Set someone's manager.
     *
     * @return array<string,string> errors; empty on success
     */
    public function setManager(int $employeeId, ?int $managerId): array
    {
        if ($managerId !== null) {
            if ($managerId === $employeeId) {
                return ['manager_id' => 'Somebody cannot report to themselves.'];
            }
            if ($this->find($managerId) === null) {
                return ['manager_id' => 'No such manager.'];
            }
            if ($this->wouldLoop($employeeId, $managerId)) {
                // A loop makes every traversal of the hierarchy run forever — an approval
                // chain, an org chart, a roll-up report.
                return ['manager_id' => 'That would create a loop in the reporting line.'];
            }
        }
        $this->db->update('hr_employees', [
            'manager_id' => $managerId,
            'updated_at' => $this->clock->now(),
        ], ['id' => $employeeId]);

        return [];
    }

    /**
     * Record that somebody has left.
     *
     * Their record stays: payroll, appraisals and statutory reporting all depend on it, and
     * deleting it is how a company loses the evidence it needs two years later. Anyone
     * reporting to them is detached, so the hierarchy does not point at a leaver.
     *
     * @return array<string,string> errors; empty on success
     */
    public function markLeft(int $id, string $leftOn, ?int $replacementManagerId = null): array
    {
        $employee = $this->find($id);
        if ($employee === null) {
            return ['id' => 'No such employee.'];
        }
        $leftOn = substr(trim($leftOn), 0, 10);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $leftOn)) {
            return ['left_on' => 'Give a leaving date as YYYY-MM-DD.'];
        }
        if ($leftOn < (string)$employee['joined_on']) {
            return ['left_on' => 'The leaving date is before the joining date.'];
        }

        $this->db->transaction(function (Connection $db) use ($id, $leftOn, $replacementManagerId): void {
            $db->update('hr_employees', [
                'manager_id' => $replacementManagerId,
                'updated_at' => $this->clock->now(),
            ], ['manager_id' => $id]);

            $db->update('hr_employees', [
                'status'     => 'left',
                'left_on'    => $leftOn,
                'updated_at' => $this->clock->now(),
            ], ['id' => $id]);
        });

        return [];
    }

    /** @return array<string,mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->first('SELECT * FROM hr_employees WHERE id = ?', [$id]);
    }

    /** @return array<string,mixed>|null */
    public function findByNumber(string $employeeNo): ?array
    {
        return $this->db->first('SELECT * FROM hr_employees WHERE employee_no = ?', [trim($employeeNo)]);
    }

    /** @return array<string,mixed>|null */
    public function findByUser(int $userId): ?array
    {
        return $this->db->first('SELECT * FROM hr_employees WHERE user_id = ?', [$userId]);
    }

    /** @return list<array<string,mixed>> */
    public function active(string $department = ''): array
    {
        if ($department !== '') {
            return $this->db->all(
                "SELECT * FROM hr_employees WHERE status = 'active' AND department = ? ORDER BY name",
                [$department]
            );
        }

        return $this->db->all("SELECT * FROM hr_employees WHERE status = 'active' ORDER BY name");
    }

    /** @return list<array<string,mixed>> */
    public function reportsTo(int $managerId): array
    {
        return $this->db->all(
            "SELECT * FROM hr_employees WHERE manager_id = ? AND status = 'active' ORDER BY name",
            [$managerId]
        );
    }

    /** Headcount by department, active people only. @return array<string,int> */
    public function headcountByDepartment(): array
    {
        $out = [];
        foreach ($this->db->all(
            "SELECT department, COUNT(*) AS n FROM hr_employees WHERE status = 'active' GROUP BY department ORDER BY department"
        ) as $row) {
            $out[(string)$row['department'] !== '' ? (string)$row['department'] : 'Unassigned'] = (int)$row['n'];
        }

        return $out;
    }

    /**
     * Whether making $managerId the manager of $employeeId would create a cycle.
     *
     * Walks up from the proposed manager looking for the employee. The depth limit is a
     * backstop: a loop already in the data from a direct database edit must not hang this
     * check too.
     */
    private function wouldLoop(int $employeeId, int $managerId): bool
    {
        $seen = [];
        $current = $managerId;
        for ($depth = 0; $depth < 100 && $current > 0; $depth++) {
            if ($current === $employeeId || isset($seen[$current])) {
                return true;
            }
            $seen[$current] = true;
            $current = (int)($this->db->value('SELECT manager_id FROM hr_employees WHERE id = ?', [$current]) ?? 0);
        }

        return false;
    }

    private function nextNumber(): string
    {
        $last = (string)$this->db->value(
            "SELECT employee_no FROM hr_employees WHERE employee_no LIKE 'EMP-%' ORDER BY employee_no DESC LIMIT 1"
        );
        $n = $last !== '' ? (int)substr($last, 4) + 1 : 1;

        return sprintf('EMP-%04d', $n);
    }
}
