<?php

declare(strict_types=1);

namespace Platform\Hrms;

use Platform\Core\Database\Connection;
use Platform\Core\Support\Clock;

/**
 * Leave requests, approvals and balances.
 *
 * Three rules this class exists to hold, each of which is cheap here and expensive once a
 * year's records depend on it:
 *
 * 1. **A balance is only deducted on approval, inside a transaction.** Deducting when the
 *    request is submitted means a rejected request silently costs someone a day; deducting
 *    outside a transaction means two approvals racing can both pass the balance check.
 * 2. **An approved request is not edited.** It has been counted and may have been planned
 *    around. Changing it means cancelling it, which credits the balance back.
 * 3. **Overlapping requests are refused.** Two approved requests for the same day deduct
 *    twice for one absence, and the error surfaces as an unexplained missing day.
 */
final class Leave
{
    public const STATUSES = ['pending', 'approved', 'rejected', 'cancelled'];

    public function __construct(
        private readonly Connection $db,
        private readonly WorkingDays $workingDays,
        private readonly Clock $clock = new Clock(),
    ) {
    }

    /**
     * Submit a request.
     *
     * @param array<string,mixed> $data
     * @return array{0:int|null,1:array<string,string>}
     */
    public function request(array $data): array
    {
        $employeeId = (int)($data['employee_id'] ?? 0);
        $typeId = (int)($data['leave_type_id'] ?? 0);
        $startsOn = substr(trim((string)($data['starts_on'] ?? '')), 0, 10);
        $endsOn = substr(trim((string)($data['ends_on'] ?? '')), 0, 10) ?: $startsOn;
        $halfDay = (string)($data['half_day'] ?? '');
        $reason = trim((string)($data['reason'] ?? ''));

        $errors = [];
        $type = $this->db->first('SELECT * FROM hr_leave_types WHERE id = ? AND active = 1', [$typeId]);
        if ($type === null) {
            $errors['leave_type_id'] = 'Choose a leave type.';
        }
        if ($this->db->first('SELECT id FROM hr_employees WHERE id = ? AND status = ?', [$employeeId, 'active']) === null) {
            $errors['employee_id'] = 'No such active employee.';
        }

        $days = $this->workingDays->between($startsOn, $endsOn);
        if ($days === 0) {
            // Either the dates are backwards, malformed, or the whole range is weekend and
            // holidays — in every case there is nothing to approve.
            $errors['starts_on'] = 'Those dates contain no working days.';
        }
        if ($halfDay !== '') {
            if ($startsOn !== $endsOn) {
                $errors['half_day'] = 'A half day applies to a single date.';
            } elseif (!in_array($halfDay, ['morning', 'afternoon'], true)) {
                $errors['half_day'] = 'A half day is either morning or afternoon.';
            } else {
                $days = 50;
            }
        }
        if ($type !== null && (int)$type['requires_note'] === 1 && $reason === '') {
            $errors['reason'] = 'This leave type needs a reason.';
        }
        if ($errors === [] && $this->overlaps($employeeId, $startsOn, $endsOn)) {
            // Two approved requests for one day deduct twice for one absence.
            $errors['starts_on'] = 'You already have leave booked over these dates.';
        }
        if ($errors !== []) {
            return [null, $errors];
        }

        $id = $this->db->insert('hr_leave_requests', [
            'employee_id'   => $employeeId,
            'leave_type_id' => $typeId,
            'starts_on'     => $startsOn,
            'ends_on'       => $endsOn,
            'days_x100'     => $days,
            'half_day'      => $halfDay,
            'reason'        => mb_substr($reason, 0, 500),
            'status'        => 'pending',
            'created_at'    => $this->clock->now(),
            'updated_at'    => $this->clock->now(),
        ]);

        return [$id, []];
    }

    /**
     * Approve a request and deduct the balance.
     *
     * The check and the deduction are one transaction: separately, two approvals racing can
     * both read the same balance, both find it sufficient, and both deduct.
     *
     * @return array<string,string> errors; empty on success
     */
    public function approve(int $id, ?int $deciderId = null, string $note = ''): array
    {
        $request = $this->find($id);
        if ($request === null) {
            return ['id' => 'No such request.'];
        }
        if ((string)$request['status'] !== 'pending') {
            return ['status' => 'Only a pending request can be approved.'];
        }

        return $this->db->transaction(function (Connection $db) use ($request, $id, $deciderId, $note): array {
            $year = (int)substr((string)$request['starts_on'], 0, 4);
            $balance = $this->balanceRow($db, (int)$request['employee_id'], (int)$request['leave_type_id'], $year);
            $available = (int)$balance['entitled_x100'] + (int)$balance['carried_x100'] - (int)$balance['taken_x100'];

            if ((int)$request['days_x100'] > $available) {
                return ['days' => sprintf(
                    'Only %s day(s) remain; this request is for %s.',
                    WorkingDays::format($available),
                    WorkingDays::format((int)$request['days_x100'])
                )];
            }

            $db->update('hr_leave_balances', [
                'taken_x100' => (int)$balance['taken_x100'] + (int)$request['days_x100'],
                'updated_at' => $this->clock->now(),
            ], ['id' => (int)$balance['id']]);

            $db->update('hr_leave_requests', [
                'status'        => 'approved',
                'decided_by'    => $deciderId,
                'decided_at'    => $this->clock->now(),
                'decision_note' => mb_substr(trim($note), 0, 500),
                'updated_at'    => $this->clock->now(),
            ], ['id' => $id]);

            return [];
        });
    }

    /** @return array<string,string> errors; empty on success */
    public function reject(int $id, ?int $deciderId = null, string $note = ''): array
    {
        $request = $this->find($id);
        if ($request === null) {
            return ['id' => 'No such request.'];
        }
        if ((string)$request['status'] !== 'pending') {
            return ['status' => 'Only a pending request can be rejected.'];
        }
        if (trim($note) === '') {
            // A rejection with no reason is one the employee has to come and ask about.
            return ['decision_note' => 'Say why the request was rejected.'];
        }

        $this->db->update('hr_leave_requests', [
            'status'        => 'rejected',
            'decided_by'    => $deciderId,
            'decided_at'    => $this->clock->now(),
            'decision_note' => mb_substr(trim($note), 0, 500),
            'updated_at'    => $this->clock->now(),
        ], ['id' => $id]);

        return [];
    }

    /**
     * Cancel a request, crediting the balance back when it had been approved.
     *
     * This is the only way to undo an approval, because the deduction has to be reversed
     * and leaving that to the caller means it is sometimes forgotten.
     *
     * @return array<string,string> errors; empty on success
     */
    public function cancel(int $id): array
    {
        $request = $this->find($id);
        if ($request === null) {
            return ['id' => 'No such request.'];
        }
        if (in_array((string)$request['status'], ['rejected', 'cancelled'], true)) {
            return ['status' => 'This request is already closed.'];
        }

        $this->db->transaction(function (Connection $db) use ($request, $id): void {
            if ((string)$request['status'] === 'approved') {
                $year = (int)substr((string)$request['starts_on'], 0, 4);
                $balance = $this->balanceRow($db, (int)$request['employee_id'], (int)$request['leave_type_id'], $year);
                $db->update('hr_leave_balances', [
                    // max(0, …) so a balance corrected by hand cannot be pushed negative by
                    // a cancellation.
                    'taken_x100' => max(0, (int)$balance['taken_x100'] - (int)$request['days_x100']),
                    'updated_at' => $this->clock->now(),
                ], ['id' => (int)$balance['id']]);
            }
            $db->update('hr_leave_requests', [
                'status'     => 'cancelled',
                'updated_at' => $this->clock->now(),
            ], ['id' => $id]);
        });

        return [];
    }

    /** @return array<string,mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->first('SELECT * FROM hr_leave_requests WHERE id = ?', [$id]);
    }

    /**
     * What an employee has left, by leave type.
     *
     * @return list<array<string,mixed>>
     */
    public function balances(int $employeeId, ?int $year = null): array
    {
        $year ??= (int)substr($this->clock->today(), 0, 4);
        $rows = $this->db->all(
            'SELECT t.id AS leave_type_id, t.code, t.name, t.annual_days_x100,
                    b.entitled_x100, b.carried_x100, b.taken_x100
             FROM hr_leave_types t
             LEFT JOIN hr_leave_balances b
               ON b.leave_type_id = t.id AND b.employee_id = ? AND b.year = ?
             WHERE t.active = 1
             ORDER BY t.name',
            [$employeeId, $year]
        );

        $out = [];
        foreach ($rows as $row) {
            // A type with no balance row yet shows its entitlement rather than nothing: a
            // blank reads as "no leave", which is not what an unused allowance means.
            $entitled = $row['entitled_x100'] === null ? (int)$row['annual_days_x100'] : (int)$row['entitled_x100'];
            $carried = (int)($row['carried_x100'] ?? 0);
            $taken = (int)($row['taken_x100'] ?? 0);
            $out[] = [
                'leave_type_id' => (int)$row['leave_type_id'],
                'code'          => (string)$row['code'],
                'name'          => (string)$row['name'],
                'entitled_x100' => $entitled,
                'carried_x100'  => $carried,
                'taken_x100'    => $taken,
                'remaining_x100' => $entitled + $carried - $taken,
            ];
        }

        return $out;
    }

    /** @return list<array<string,mixed>> */
    public function pending(?int $managerId = null): array
    {
        if ($managerId !== null) {
            return $this->db->all(
                "SELECT r.*, e.name AS employee_name, t.name AS leave_type_name
                 FROM hr_leave_requests r
                 JOIN hr_employees e ON e.id = r.employee_id
                 JOIN hr_leave_types t ON t.id = r.leave_type_id
                 WHERE r.status = 'pending' AND e.manager_id = ?
                 ORDER BY r.starts_on",
                [$managerId]
            );
        }

        return $this->db->all(
            "SELECT r.*, e.name AS employee_name, t.name AS leave_type_name
             FROM hr_leave_requests r
             JOIN hr_employees e ON e.id = r.employee_id
             JOIN hr_leave_types t ON t.id = r.leave_type_id
             WHERE r.status = 'pending'
             ORDER BY r.starts_on"
        );
    }

    /**
     * Who is away on a given date.
     *
     * The query a team actually needs before planning anything.
     *
     * @return list<array<string,mixed>>
     */
    public function awayOn(string $date): array
    {
        $date = substr(trim($date), 0, 10);

        return $this->db->all(
            "SELECT r.*, e.name AS employee_name, e.department, t.name AS leave_type_name
             FROM hr_leave_requests r
             JOIN hr_employees e ON e.id = r.employee_id
             JOIN hr_leave_types t ON t.id = r.leave_type_id
             WHERE r.status = 'approved' AND ? BETWEEN r.starts_on AND r.ends_on
             ORDER BY e.name",
            [$date]
        );
    }

    /** Set or adjust an entitlement, creating the balance row if needed. */
    public function setEntitlement(int $employeeId, int $leaveTypeId, int $year, int $entitledX100, int $carriedX100 = 0): void
    {
        $balance = $this->balanceRow($this->db, $employeeId, $leaveTypeId, $year);
        $this->db->update('hr_leave_balances', [
            'entitled_x100' => $entitledX100,
            'carried_x100'  => $carriedX100,
            'updated_at'    => $this->clock->now(),
        ], ['id' => (int)$balance['id']]);
    }

    private function overlaps(int $employeeId, string $startsOn, string $endsOn): bool
    {
        return $this->db->value(
            "SELECT 1 FROM hr_leave_requests
             WHERE employee_id = ? AND status IN ('pending','approved')
               AND starts_on <= ? AND ends_on >= ?
             LIMIT 1",
            [$employeeId, $endsOn, $startsOn]
        ) !== null;
    }

    /**
     * The balance row for a year, created on demand from the type's annual entitlement.
     *
     * @return array<string,mixed>
     */
    private function balanceRow(Connection $db, int $employeeId, int $leaveTypeId, int $year): array
    {
        $balance = $db->first(
            'SELECT * FROM hr_leave_balances WHERE employee_id = ? AND leave_type_id = ? AND year = ?',
            [$employeeId, $leaveTypeId, $year]
        );
        if ($balance !== null) {
            return $balance;
        }

        $annual = (int)$db->value('SELECT annual_days_x100 FROM hr_leave_types WHERE id = ?', [$leaveTypeId]);
        $db->insert('hr_leave_balances', [
            'employee_id'   => $employeeId,
            'leave_type_id' => $leaveTypeId,
            'year'          => $year,
            'entitled_x100' => $annual,
            'updated_at'    => $this->clock->now(),
        ]);

        /** @var array<string,mixed> $created */
        $created = $db->first(
            'SELECT * FROM hr_leave_balances WHERE employee_id = ? AND leave_type_id = ? AND year = ?',
            [$employeeId, $leaveTypeId, $year]
        );

        return $created;
    }
}
