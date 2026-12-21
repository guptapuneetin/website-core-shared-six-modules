<?php

declare(strict_types=1);

use Platform\Core\Database\Connection;

/**
 * HR schema: employees, leave types and balances, leave requests, attendance and appraisals.
 *
 * An employee is a record in its own right, not a flag on a user account. People are hired
 * before they have a login and keep a record after they leave, and payroll history must
 * survive the account being disabled. `user_id` links to the account when there is one.
 *
 * Leave is held as days × 100 (an integer), so a half day is 50 and a quarter day 25 without
 * floating-point balances that drift over a year of accruals.
 *
 * Foreign keys are declared as table-level FOREIGN KEY clauses, not inline on the column.
 * MySQL parses but silently ignores an inline REFERENCES on InnoDB, so an ON DELETE written
 * that way works on SQLite and quietly does nothing on MySQL — the worst kind of difference,
 * because the tests pass and the production database keeps orphans nobody looks for.
 */
return function (Connection $db): void {
    $auto = $db->driver() === 'mysql' ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';

    $db->run("CREATE TABLE IF NOT EXISTS hr_employees (
        id {$auto},
        user_id INT NULL,
        employee_no VARCHAR(32) NOT NULL,
        name VARCHAR(191) NOT NULL,
        email VARCHAR(191) NOT NULL DEFAULT '',
        phone VARCHAR(48) NOT NULL DEFAULT '',
        job_title VARCHAR(128) NOT NULL DEFAULT '',
        department VARCHAR(128) NOT NULL DEFAULT '',
        manager_id INT NULL,
        employment_type VARCHAR(32) NOT NULL DEFAULT 'permanent',
        joined_on VARCHAR(10) NOT NULL,
        left_on VARCHAR(10) NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'active',
        created_at VARCHAR(25) NOT NULL,
        updated_at VARCHAR(25) NOT NULL,
        FOREIGN KEY (manager_id) REFERENCES hr_employees(id) ON DELETE SET NULL
    )");
    $db->run('CREATE UNIQUE INDEX IF NOT EXISTS ux_hr_employees_no ON hr_employees (employee_no)');
    $db->run('CREATE INDEX IF NOT EXISTS ix_hr_employees_status ON hr_employees (status, name)');
    $db->run('CREATE INDEX IF NOT EXISTS ix_hr_employees_manager ON hr_employees (manager_id)');

    $db->run("CREATE TABLE IF NOT EXISTS hr_leave_types (
        id {$auto},
        code VARCHAR(32) NOT NULL,
        name VARCHAR(128) NOT NULL,
        annual_days_x100 INT NOT NULL DEFAULT 0,
        carry_forward_max_x100 INT NOT NULL DEFAULT 0,
        paid INT NOT NULL DEFAULT 1,
        requires_note INT NOT NULL DEFAULT 0,
        active INT NOT NULL DEFAULT 1
    )");
    $db->run('CREATE UNIQUE INDEX IF NOT EXISTS ux_hr_leave_types_code ON hr_leave_types (code)');

    $db->run("CREATE TABLE IF NOT EXISTS hr_leave_balances (
        id {$auto},
        employee_id INT NOT NULL,
        leave_type_id INT NOT NULL,
        year INT NOT NULL,
        entitled_x100 INT NOT NULL DEFAULT 0,
        carried_x100 INT NOT NULL DEFAULT 0,
        taken_x100 INT NOT NULL DEFAULT 0,
        updated_at VARCHAR(25) NOT NULL,
        FOREIGN KEY (employee_id) REFERENCES hr_employees(id) ON DELETE CASCADE,
        FOREIGN KEY (leave_type_id) REFERENCES hr_leave_types(id) ON DELETE CASCADE
    )");
    // One balance row per employee, type and year — the uniqueness is what stops two
    // concurrent approvals from creating two rows and each deducting from its own.
    $db->run('CREATE UNIQUE INDEX IF NOT EXISTS ux_hr_balance ON hr_leave_balances (employee_id, leave_type_id, year)');

    $db->run("CREATE TABLE IF NOT EXISTS hr_leave_requests (
        id {$auto},
        employee_id INT NOT NULL,
        leave_type_id INT NOT NULL,
        starts_on VARCHAR(10) NOT NULL,
        ends_on VARCHAR(10) NOT NULL,
        days_x100 INT NOT NULL DEFAULT 0,
        half_day VARCHAR(16) NOT NULL DEFAULT '',
        reason VARCHAR(500) NOT NULL DEFAULT '',
        status VARCHAR(16) NOT NULL DEFAULT 'pending',
        decided_by INT NULL,
        decided_at VARCHAR(25) NULL,
        decision_note VARCHAR(500) NOT NULL DEFAULT '',
        created_at VARCHAR(25) NOT NULL,
        updated_at VARCHAR(25) NOT NULL,
        FOREIGN KEY (employee_id) REFERENCES hr_employees(id) ON DELETE CASCADE,
        FOREIGN KEY (leave_type_id) REFERENCES hr_leave_types(id) ON DELETE CASCADE
    )");
    $db->run('CREATE INDEX IF NOT EXISTS ix_hr_leave_requests ON hr_leave_requests (employee_id, starts_on)');
    $db->run('CREATE INDEX IF NOT EXISTS ix_hr_leave_pending ON hr_leave_requests (status, starts_on)');

    $db->run("CREATE TABLE IF NOT EXISTS hr_attendance (
        id {$auto},
        employee_id INT NOT NULL,
        on_date VARCHAR(10) NOT NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'present',
        minutes INT NOT NULL DEFAULT 0,
        note VARCHAR(255) NOT NULL DEFAULT '',
        recorded_by INT NULL,
        created_at VARCHAR(25) NOT NULL,
        updated_at VARCHAR(25) NOT NULL,
        FOREIGN KEY (employee_id) REFERENCES hr_employees(id) ON DELETE CASCADE
    )");
    // One record per person per day. Without this a double submission shows as two days
    // worked, and the month's total is wrong in a way nobody notices until payroll.
    $db->run('CREATE UNIQUE INDEX IF NOT EXISTS ux_hr_attendance ON hr_attendance (employee_id, on_date)');

    $db->run("CREATE TABLE IF NOT EXISTS hr_holidays (
        id {$auto},
        on_date VARCHAR(10) NOT NULL,
        name VARCHAR(128) NOT NULL,
        region VARCHAR(64) NOT NULL DEFAULT ''
    )");
    $db->run('CREATE UNIQUE INDEX IF NOT EXISTS ux_hr_holidays ON hr_holidays (on_date, region)');

    $db->run("CREATE TABLE IF NOT EXISTS hr_appraisals (
        id {$auto},
        employee_id INT NOT NULL,
        period VARCHAR(32) NOT NULL,
        reviewer_id INT NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'draft',
        rating INT NULL,
        strengths TEXT NOT NULL DEFAULT '',
        development TEXT NOT NULL DEFAULT '',
        goals TEXT NOT NULL DEFAULT '',
        employee_comment TEXT NOT NULL DEFAULT '',
        submitted_at VARCHAR(25) NULL,
        created_at VARCHAR(25) NOT NULL,
        updated_at VARCHAR(25) NOT NULL,
        FOREIGN KEY (employee_id) REFERENCES hr_employees(id) ON DELETE CASCADE
    )");
    $db->run('CREATE INDEX IF NOT EXISTS ix_hr_appraisals ON hr_appraisals (employee_id, period)');
};
