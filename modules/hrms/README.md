# platform/hrms

Employees, leave, attendance and appraisals. Built on
[`platform/core`](../../core) for the database layer, users and sign-in.

## Install

```bash
composer require platform/hrms
php bin/migrate.php config.php
```

## Using it

```php
use Platform\Core\App;
use Platform\Hrms\{Employees, Leave, WorkingDays};

$app = App::boot(__DIR__ . '/config.php');
$employees   = new Employees($app->db(), $app->clock);
$workingDays = new WorkingDays($app->db(), [6, 7], 'TN');  // weekend days, holiday region
$leave       = new Leave($app->db(), $workingDays, $app->clock);
```

Set up leave types and entitlements once:

```php
$app->db()->insert('hr_leave_types', [
    'code' => 'AL', 'name' => 'Annual leave', 'annual_days_x100' => 2000, 'paid' => 1, 'active' => 1,
]);
$leave->setEntitlement($employeeId, $annualLeaveTypeId, 2026, 2000, 500); // 20 days + 5 carried
```

## The decisions worth knowing

**An employee is a record, not a flag on a user account.** People are hired before they have
a login and keep a record after they leave. `markLeft()` sets a leaving date and takes them
out of the active lists; nothing deletes an employee, because payroll, appraisals and
statutory reporting all depend on that history. Marking a manager as left reassigns their
team rather than leaving the hierarchy pointing at a leaver.

**Reporting lines cannot loop.** `setManager()` walks up the proposed chain first. A loop
makes every traversal — an approval chain, an org chart, a roll-up report — run forever.

**Days are integers of hundredths** (a half day is 50). Floating-point balances drift across
a year of accruals, and the drift shows up as a fraction of a day nobody can account for.

**Weekends are configurable and holidays are regional.** A week off counted as 7 days instead
of 5 takes two days from somebody's balance that they never used, and Friday-Saturday
weekends are normal in much of the Gulf. Public holidays inside a leave range are not
deducted — nobody spends annual leave on a holiday.

**Balances are deducted on approval, inside a transaction.** Deducting at submission means a
rejected request silently costs somebody a day; deducting outside a transaction means two
approvals racing can both pass the balance check and both deduct.

**Approved leave is not edited — it is cancelled.** Cancelling is the only way to undo an
approval, because the deduction has to be reversed, and a caller left to remember that will
sometimes forget.

**Overlapping requests are refused.** Two approved requests covering the same day deduct
twice for one absence, and it surfaces months later as an unexplained missing day.

**A rejection needs a reason**, otherwise the employee has to come and ask what happened.

**Attendance is one row per person per day** (enforced by a unique index). Without it a double
submission shows as two days worked, and the month's total is wrong in a way nobody notices
until payroll.

**A leave type with no balance row yet shows its entitlement, not zero.** A blank reads as
"no leave", which is not what an unused allowance means.

## Useful queries

```php
$leave->pending($managerId);              // this manager's team's requests
$leave->awayOn('2026-01-07');             // who is out, before planning anything
$leave->balances($employeeId, 2026);      // remaining days by type
$employees->headcountByDepartment();      // active people only
```

## Tests

```bash
composer test        # PHPUnit
php tests/run.php    # plain PHP (expects the core at ../../core)
```

40 tests covering working-day counting, the approval transaction, overlap refusal, balance
credit on cancellation, half days, leaver handling and reporting-line loops.
