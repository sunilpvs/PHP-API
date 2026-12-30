<?php
// Monthly manager approval of attendance. Table structure: db_scripts/attendance-management.sql

require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/DbController.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/Logger.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/utils/GraphHelper.php';
require_once __DIR__ . '/payslips/PayrollInputGuard.php';

class AttendanceApproval
{
    private const APPROVAL_TIMEZONE = 'Asia/Kolkata';
    private const STATUS_MODULE = 'HRSM';
    private const STATUS_CODES = [
        'PENDING' => 'P',
        'APPROVED' => 'A',
        'REJECTED' => 'R',
    ];

    private $conn;
    private $logger;
    private $graphHelper;

    private function withUnlockedEmployees(array $employeeIds, $year, $month, array &$blocked, callable $operation)
    {
        $employeeIds = array_values(array_unique(array_map('intval', $employeeIds)));
        sort($employeeIds, SORT_NUMERIC);
        $locks = [];
        $eligible = [];
        $period = sprintf('%04d-%02d-01', $year, $month);
        try {
            foreach ($employeeIds as $employeeId) {
                $lock = PayrollInputGuard::acquireEmployeeLock($this->conn, $employeeId);
                $locks[] = $lock;
                try {
                    PayrollInputGuard::assertMonthOpen($this->conn, $employeeId, $period, 'attendance');
                    $eligible[$employeeId] = true;
                } catch (PayrollInputLockedException $e) {
                    $blocked[$employeeId] = $e->getMessage();
                }
            }
            return $operation($eligible);
        } finally {
            foreach (array_reverse($locks) as $lock) {
                PayrollInputGuard::releaseEmployeeLock($this->conn, $lock);
            }
        }
    }

    public function __construct()
    {
        $this->conn = new DBController();
        $this->graphHelper = new GraphHelper();
        $config = parse_ini_file($_SERVER['DOCUMENT_ROOT'] . '/app.ini');
        $debugMode = isset($config['generic']['DEBUG_MODE']) && in_array(strtolower($config['generic']['DEBUG_MODE']), ['1', 'true'], true);
        $logDir = $_SERVER['DOCUMENT_ROOT'] . '/logs';
        $this->logger = new Logger($debugMode, $logDir);
    }

    // First IST date and time on which the manager can approve the given attendance month.
    public function getApprovableAt($year, $month, $approvalDay, $approvalTime = '16:00')
    {
        if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', (string)$approvalTime)) {
            throw new InvalidArgumentException('APPROVAL_TIME must be a valid 24-hour time in HH:MM format (IST).');
        }

        $approvalDay = strtoupper(trim((string)$approvalDay));
        if ($approvalDay !== 'LAST_DAY'
            && (!ctype_digit($approvalDay) || (int)$approvalDay < 1 || (int)$approvalDay > 28)) {
            throw new InvalidArgumentException('APPROVAL_DAY_OF_MONTH must be between 1 and 28, or LAST_DAY.');
        }

        $timezone = new DateTimeZone(self::APPROVAL_TIMEZONE);
        $date = new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month), $timezone);
        if ($approvalDay === 'LAST_DAY') {
            $date = $date->modify('last day of this month');
        } else {
            $date = $date->modify('+' . ((int)$approvalDay - 1) . ' days');
        }
        [$hour, $minute] = array_map('intval', explode(':', (string)$approvalTime));
        return $date->setTime($hour, $minute);
    }

    // Keep the date-only field for existing API clients.
    public function getApprovableFrom($year, $month, $approvalDay, $approvalTime = '16:00')
    {
        return $this->getApprovableAt($year, $month, $approvalDay, $approvalTime)->format('Y-m-d');
    }

    public function isApprovalWindowOpen($year, $month, $approvalDay, $approvalTime = '16:00')
    {
        $now = new DateTimeImmutable('now', new DateTimeZone(self::APPROVAL_TIMEZONE));
        return $now >= $this->getApprovableAt($year, $month, $approvalDay, $approvalTime);
    }

    public function getApproval($employeeId, $year, $month, $module, $username)
    {
        $query = "SELECT a.*, s.id AS status_id, s.code AS status_code, s.status AS status_name
                  FROM tbl_attendance_approval a
                  JOIN tbl_status s ON s.id = a.status
                  WHERE a.employee_id = ? AND a.year = ? AND a.month = ?";
        $params = [$employeeId, $year, $month];
        $this->logger->logQuery($query, $params, 'classes', $module, $username);
        $row = $this->conn->runSingle($query, $params);
        return $row ?: null;
    }

    public function getApprovalById($id, $module, $username)
    {
        $query = "SELECT a.*, s.id AS status_id, s.code AS status_code, s.status AS status_name
                  FROM tbl_attendance_approval a
                  JOIN tbl_status s ON s.id = a.status
                  WHERE a.id = ?";
        $this->logger->logQuery($query, [$id], 'classes', $module, $username);
        $row = $this->conn->runSingle($query, [$id]);
        return $row ?: null;
    }

    public function getApprovalStatusMap($year, $month, $module, $username)
    {
        $query = "SELECT a.employee_id, s.id AS status_id, s.code AS status_code, s.status AS status
                  FROM tbl_attendance_approval a
                  JOIN tbl_status s ON s.id = a.status
                  WHERE a.year = ? AND a.month = ?";
        $this->logger->logQuery($query, [$year, $month], 'classes', $module, $username);
        $map = [];
        foreach ($this->conn->runQuery($query, [$year, $month]) as $row) {
            $map[(int)$row['employee_id']] = [
                'status_id' => (int)$row['status_id'],
                'status_code' => $row['status_code'],
                'status' => $row['status'],
            ];
        }
        return $map;
    }

    public function getStatusId($code)
    {
        $code = strtoupper(trim((string)$code));
        if (isset(self::STATUS_CODES[$code])) {
            $code = self::STATUS_CODES[$code];
        }

        $query = 'SELECT id FROM tbl_status WHERE code = ? AND module = ?';

        $row = $this->conn->runSingle($query, [$code, self::STATUS_MODULE]);
        if (!$row) {
            throw new InvalidArgumentException('Invalid attendance status: ' . $code);
        }
        return (int)$row['id'];
    }

    // Creates the approval record on the first entry of the month and resolves the manager.
    // A rejected month moves back to PENDING when it is edited again.
    public function ensureApproval(array $employee, $year, $month, $authToken, $createdBy, $module, $username)
    {
        $approval = $this->getApproval($employee['id'], $year, $month, $module, $username);
        if ($approval) {
            if ($approval['status_code'] === 'R') {
                $pendingId = $this->getStatusId('PENDING');
                $rejectedId = $this->getStatusId('REJECTED');
                $query = 'UPDATE tbl_attendance_approval SET status = ? WHERE id = ? AND status = ?';
                $this->logger->logQuery($query, [$pendingId, $approval['id'], $rejectedId], 'classes', $module, $username);
                $this->conn->update($query, [$pendingId, $approval['id'], $rejectedId]);
                $approval = $this->getApproval($employee['id'], $year, $month, $module, $username);
            }
            return $approval;
        }

        $manager = $this->graphHelper->getManagerForUser($authToken, $employee['email'], $module, $username);
        $approverName = $manager['displayName'] ?? null;
        $approverEmail = $manager['mail'] ?? null;
        if (!$approverEmail) {
            $config = parse_ini_file($_SERVER['DOCUMENT_ROOT'] . '/app.ini', true);
            $approverName = $config['leave-management']['FALLBACK_APPROVER_NAME'] ?? 'HR Team';
            $approverEmail = $config['leave-management']['FALLBACK_APPROVER_EMAIL'] ?? null;
        }

        $pendingId = $this->getStatusId('PENDING');
        $query = 'INSERT IGNORE INTO tbl_attendance_approval (employee_id, year, month, status, approver_name, approver_email, created_by)
                  VALUES (?, ?, ?, ?, ?, ?, ?)';
        $params = [$employee['id'], $year, $month, $pendingId, $approverName, $approverEmail, $createdBy];
        $this->logger->logQuery($query, $params, 'classes', $module, $username);
        $this->conn->insert($query, $params, 'Attendance approval created');
        return $this->getApproval($employee['id'], $year, $month, $module, $username);
    }

    public function getApprovalsForApprover($email, $status, $module, $username)
    {
        $statusId = $this->getStatusId($status);
        $query = "SELECT a.id, a.employee_id, a.year, a.month,
                         s.id AS status_id, s.code AS status_code, s.status AS status,
                         a.approver_name, a.approver_email,
                         a.manager_comments, a.actioned_at, emp.emp_code,
                         CASE WHEN p.status = 'LOCKED' THEN 1 ELSE 0 END AS payslip_locked,
                         CONCAT(cont.f_name, ' ', cont.l_name) AS employee_name, cont.email AS employee_email
                  FROM tbl_attendance_approval a
                  JOIN tbl_employee emp ON emp.id = a.employee_id
                  JOIN tbl_contact cont ON cont.id = emp.contact_id
                  JOIN tbl_status s ON s.id = a.status
                  LEFT JOIN hr_payslip p ON p.employee_id = a.employee_id
                    AND p.payroll_period = CONCAT(a.year, '-', LPAD(a.month, 2, '0'), '-01')
                  WHERE LOWER(a.approver_email) = LOWER(?) AND a.status = ?
                  ORDER BY a.year DESC, a.month DESC, emp.emp_code";
        $params = [$email, $statusId];
        $this->logger->logQuery($query, $params, 'classes', $module, $username);
        return $this->conn->runQuery($query, $params);
    }

    public function getEmployeeMonthApprovals($year, $month, $statusCode, $employeeIds, $module, $username)
    {
        $query = "SELECT a.id, a.employee_id, a.year, a.month, s.code AS status_code
                  FROM tbl_attendance_approval a
                  JOIN tbl_status s ON s.id = a.status
                  WHERE a.year = ? AND a.month = ?";
        $params = [$year, $month];

        if ($statusCode !== null) {
            $statusCode = strtoupper(trim((string)$statusCode));
            if (!in_array($statusCode, ['P', 'A', 'R'], true)) {
                throw new InvalidArgumentException('Invalid attendance approval status.');
            }
            $query .= ' AND s.code = ?';
            $params[] = $statusCode;
        }

        if ($employeeIds !== null) {
            $employeeIds = array_values(array_unique(array_map('intval', $employeeIds)));
            if (empty($employeeIds)) {
                return [];
            }
            $query .= ' AND a.employee_id IN (' . implode(',', array_fill(0, count($employeeIds), '?')) . ')';
            $params = array_merge($params, $employeeIds);
        }

        $query .= ' ORDER BY a.employee_id';
        $this->logger->logQuery($query, $params, 'classes', $module, $username);
        return $this->conn->runQuery($query, $params);
    }

    public function assertApprovalWindowOpen($year, $month, $approvalDay, $approvalTime)
    {
        if (!$this->isApprovalWindowOpen($year, $month, $approvalDay, $approvalTime)) {
            throw new InvalidArgumentException('Attendance for this month can be approved from '
                . $this->getApprovableAt($year, $month, $approvalDay, $approvalTime)->format('Y-m-d H:i')
                . ' IST.');
        }
    }

    public function approve($id, $approverEmail, $comments, $userId, $approvalDay, $module, $username, $approvalTime, array $attendanceSummary)
    {
        return $this->decide($id, 'APPROVED', $approverEmail, $comments, $userId, $approvalDay, $module, $username, $approvalTime, $attendanceSummary);
    }

    public function reject($id, $approverEmail, $comments, $userId, $approvalDay, $module, $username, $approvalTime = '16:00')
    {
        if (trim((string)$comments) === '') {
            throw new InvalidArgumentException('Comments are required when rejecting attendance.');
        }
        return $this->decide($id, 'REJECTED', $approverEmail, $comments, $userId, $approvalDay, $module, $username, $approvalTime, null);
    }

    private function decide($id, $newStatus, $approverEmail, $comments, $userId, $approvalDay, $module, $username, $approvalTime, $attendanceSummary)
    {
        $approval = $this->getApprovalById($id, $module, $username);
        if (!$approval || strcasecmp((string)$approval['approver_email'], (string)$approverEmail) !== 0) {
            throw new InvalidArgumentException('Attendance approval request not found for this approver.');
        }
        if ($approval['status_code'] !== 'P') {
            throw new InvalidArgumentException('Only a pending attendance approval can be approved or rejected.');
        }
        $this->assertApprovalWindowOpen((int)$approval['year'], (int)$approval['month'], $approvalDay, $approvalTime);

        $lock = PayrollInputGuard::acquireEmployeeLock($this->conn, (int)$approval['employee_id']);
        try {
            PayrollInputGuard::assertMonthOpen(
                $this->conn,
                (int)$approval['employee_id'],
                sprintf('%04d-%02d-01', $approval['year'], $approval['month']),
                'attendance'
            );
            return $this->decideUnlocked($id, $newStatus, $comments, $userId, $module, $username, $approval, $attendanceSummary);
        } finally {
            PayrollInputGuard::releaseEmployeeLock($this->conn, $lock);
        }
    }

    private function decideUnlocked($id, $newStatus, $comments, $userId, $module, $username, array $approval, $attendanceSummary)
    {
        $newStatusId = $this->getStatusId($newStatus);
        $pendingId = $this->getStatusId('PENDING');
        $query = "UPDATE tbl_attendance_approval
                  SET status = ?, manager_comments = ?, actioned_by = ?, actioned_at = NOW()
                  WHERE id = ? AND status = ?";
        $params = [$newStatusId, $comments, $userId, $id, $pendingId];
        $this->logger->logQuery($query, $params, 'classes', $module, $username);
        if ($newStatus === 'APPROVED') {
            $snapshotQuery = $this->payrollSummaryUpsertQuery();
            $this->logger->logQuery($snapshotQuery, [], 'classes', $module, $username);
            return $this->conn->runTransaction(function (PDO $pdo) use ($query, $params, $snapshotQuery, $approval, $attendanceSummary) {
                $statement = $pdo->prepare($query);
                $statement->execute($params);
                if ($statement->rowCount() === 0) {
                    return false;
                }
                $this->upsertPayrollSummary($pdo, $snapshotQuery, $approval, $attendanceSummary);
                return true;
            }, 'Attendance approved and payroll summary saved');
        }

        return $this->conn->update($query, $params, 'Attendance ' . $newStatus) > 0;
    }

    // Approves every pending employee month of this approver in one go; returns the number approved.
    public function approveAll($approverEmail, $year, $month, $comments, $userId, $approvalDay, $module, $username, $approvalTime, array $snapshots, array &$blocked = [])
    {
        $ids = array_column($snapshots, 'employee_id');
        return $this->withUnlockedEmployees($ids, $year, $month, $blocked, function ($eligible) use (
            $approverEmail, $year, $month, $comments, $userId, $approvalDay, $module, $username, $approvalTime, $snapshots
        ) {
            $filtered = array_filter($snapshots, function ($snapshot) use ($eligible) {
                return isset($eligible[(int)$snapshot['employee_id']]);
            });
            return $this->approveAllUnlocked($approverEmail, $year, $month, $comments, $userId, $approvalDay, $module, $username, $approvalTime, $filtered);
        });
    }

    private function approveAllUnlocked($approverEmail, $year, $month, $comments, $userId, $approvalDay, $module, $username, $approvalTime, array $snapshots)
    {
        $this->assertApprovalWindowOpen($year, $month, $approvalDay, $approvalTime);
        if (empty($snapshots)) {
            return 0;
        }
        $approvedId = $this->getStatusId('APPROVED');
        $pendingId = $this->getStatusId('PENDING');
        $query = "UPDATE tbl_attendance_approval
                  SET status = ?, manager_comments = ?, actioned_by = ?, actioned_at = NOW()
                  WHERE id = ? AND LOWER(approver_email) = LOWER(?) AND year = ? AND month = ? AND status = ?";
        $snapshotQuery = $this->payrollSummaryUpsertQuery();
        $this->logger->logQuery($query, [], 'classes', $module, $username);
        $this->logger->logQuery($snapshotQuery, [], 'classes', $module, $username);

        return $this->conn->runTransaction(function (PDO $pdo) use (
            $snapshots,
            $query,
            $snapshotQuery,
            $approvedId,
            $pendingId,
            $comments,
            $userId,
            $approverEmail,
            $year,
            $month
        ) {
            $count = 0;
            $statement = $pdo->prepare($query);
            foreach ($snapshots as $approvalId => $snapshot) {
                if ((int)$snapshot['year'] !== (int)$year || (int)$snapshot['month'] !== (int)$month) {
                    continue;
                }
                $statement->execute([
                    $approvedId,
                    $comments,
                    $userId,
                    (int)$approvalId,
                    $approverEmail,
                    $year,
                    $month,
                    $pendingId,
                ]);
                if ($statement->rowCount() === 0) {
                    continue;
                }
                $approval = [
                    'id' => (int)$approvalId,
                    'employee_id' => (int)$snapshot['employee_id'],
                    'year' => (int)$year,
                    'month' => (int)$month,
                ];
                $this->upsertPayrollSummary($pdo, $snapshotQuery, $approval, $snapshot['summary']);
                $count++;
            }
            return $count;
        }, 'Attendance approvals and payroll summaries saved');
    }

    // HR bulk approval bypasses manager assignment, but retains the approval cutoff and payroll snapshot transaction.
    public function approveForHr(array $snapshots, $comments, $userId, $year, $month, $approvalDay, $approvalTime, $module, $username, array &$blocked = [])
    {
        $ids = array_column($snapshots, 'employee_id');
        return $this->withUnlockedEmployees($ids, $year, $month, $blocked, function ($eligible) use (
            $snapshots, $comments, $userId, $year, $month, $approvalDay, $approvalTime, $module, $username
        ) {
            $filtered = array_filter($snapshots, function ($snapshot) use ($eligible) {
                return isset($eligible[(int)$snapshot['employee_id']]);
            });
            return $this->approveForHrUnlocked($filtered, $comments, $userId, $year, $month, $approvalDay, $approvalTime, $module, $username);
        });
    }

    private function approveForHrUnlocked(array $snapshots, $comments, $userId, $year, $month, $approvalDay, $approvalTime, $module, $username)
    {
        $this->assertApprovalWindowOpen($year, $month, $approvalDay, $approvalTime);
        if (empty($snapshots)) {
            return [];
        }

        $approvedId = $this->getStatusId('APPROVED');
        $pendingId = $this->getStatusId('PENDING');
        $query = "UPDATE tbl_attendance_approval
                  SET status = ?, manager_comments = ?, actioned_by = ?, actioned_at = NOW()
                  WHERE id = ? AND employee_id = ? AND year = ? AND month = ? AND status = ?";
        $snapshotQuery = $this->payrollSummaryUpsertQuery();
        $this->logger->logQuery($query, [], 'classes', $module, $username);
        $this->logger->logQuery($snapshotQuery, [], 'classes', $module, $username);

        return $this->conn->runTransaction(function (PDO $pdo) use (
            $snapshots,
            $query,
            $snapshotQuery,
            $approvedId,
            $pendingId,
            $comments,
            $userId,
            $year,
            $month
        ) {
            $approvedEmployeeIds = [];
            $statement = $pdo->prepare($query);
            foreach ($snapshots as $snapshot) {
                if ((int)$snapshot['year'] !== (int)$year || (int)$snapshot['month'] !== (int)$month) {
                    continue;
                }
                $statement->execute([
                    $approvedId,
                    $comments,
                    $userId,
                    (int)$snapshot['approval_id'],
                    (int)$snapshot['employee_id'],
                    $year,
                    $month,
                    $pendingId,
                ]);
                if ($statement->rowCount() === 0) {
                    continue;
                }

                $approval = [
                    'id' => (int)$snapshot['approval_id'],
                    'employee_id' => (int)$snapshot['employee_id'],
                    'year' => (int)$year,
                    'month' => (int)$month,
                ];
                $this->upsertPayrollSummary($pdo, $snapshotQuery, $approval, $snapshot['summary']);
                $approvedEmployeeIds[] = (int)$snapshot['employee_id'];
            }
            return $approvedEmployeeIds;
        }, 'HR attendance approvals and payroll summaries saved');
    }

    private function payrollSummaryUpsertQuery()
    {
        return 'INSERT INTO tbl_attendance_payroll_summary
                    (approval_id, employee_id, year, month, paid_days, lop_days, half_days, present, absent, leave_days, holiday, week_off, not_marked, approved_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
                ON DUPLICATE KEY UPDATE
                    employee_id = VALUES(employee_id),
                    year = VALUES(year),
                    month = VALUES(month),
                    paid_days = VALUES(paid_days),
                    lop_days = VALUES(lop_days),
                    half_days = VALUES(half_days),
                    present = VALUES(present),
                    absent = VALUES(absent),
                    leave_days = VALUES(leave_days),
                    holiday = VALUES(holiday),
                    week_off = VALUES(week_off),
                    not_marked = VALUES(not_marked),
                    approved_at = VALUES(approved_at)';
    }

    private function upsertPayrollSummary(PDO $pdo, $query, array $approval, array $summary)
    {
        $values = [
            'paid_days' => $summary['paid_days'] ?? 0,
            'lop_days' => $summary['lop_days'] ?? 0,
            'half_days' => $summary['half_day'] ?? 0,
            'present' => $summary['present'] ?? 0,
            'absent' => $summary['absent'] ?? 0,
            'leave_days' => $summary['leave'] ?? 0,
            'holiday' => $summary['holiday'] ?? 0,
            'week_off' => $summary['week_off'] ?? 0,
            'not_marked' => $summary['not_marked'] ?? 0,
        ];
        foreach ($values as $key => $value) {
            if (!is_numeric($value) || (float)$value < 0) {
                throw new RuntimeException('Invalid attendance summary value for ' . $key . '.');
            }
        }

        $statement = $pdo->prepare($query);
        $statement->execute([
            (int)$approval['id'],
            (int)$approval['employee_id'],
            (int)$approval['year'],
            (int)$approval['month'],
            $values['paid_days'],
            $values['lop_days'],
            $values['half_days'],
            $values['present'],
            $values['absent'],
            $values['leave_days'],
            $values['holiday'],
            $values['week_off'],
            $values['not_marked'],
        ]);
    }

    // HR reopens an approved month so it can be corrected again.
    public function reopen($employeeId, $year, $month, $comments, $userId, $module, $username)
    {
        $blocked = [];
        $reopened = $this->reopenMany([$employeeId], $year, $month, $comments, $userId, $module, $username, $blocked);
        if (isset($blocked[(int)$employeeId])) {
            throw new PayrollInputLockedException($blocked[(int)$employeeId]);
        }
        return count($reopened) > 0;
    }

    public function reopenMany($employeeIds, $year, $month, $comments, $userId, $module, $username, array &$blocked = [])
    {
        $rows = $this->getEmployeeMonthApprovals($year, $month, 'A', $employeeIds, $module, $username);
        $ids = array_column($rows, 'employee_id');
        return $this->withUnlockedEmployees($ids, $year, $month, $blocked, function ($eligible) use (
            $year, $month, $comments, $userId, $module, $username
        ) {
            return $this->reopenManyUnlocked(array_keys($eligible), $year, $month, $comments, $userId, $module, $username);
        });
    }

    private function reopenManyUnlocked($employeeIds, $year, $month, $comments, $userId, $module, $username)
    {
        $pendingId = $this->getStatusId('PENDING');
        $approvedId = $this->getStatusId('APPROVED');
        $where = 'year = ? AND month = ? AND status = ?';
        $params = [$year, $month, $approvedId];
        if ($employeeIds !== null) {
            $employeeIds = array_values(array_unique(array_map('intval', $employeeIds)));
            if (empty($employeeIds)) {
                return [];
            }
            $where .= ' AND employee_id IN (' . implode(',', array_fill(0, count($employeeIds), '?')) . ')';
            $params = array_merge($params, $employeeIds);
        }

        $selectQuery = 'SELECT employee_id FROM tbl_attendance_approval WHERE ' . $where . ' FOR UPDATE';
        $updateQuery = 'UPDATE tbl_attendance_approval
                        SET status = ?, manager_comments = ?, actioned_by = ?, actioned_at = NOW()
                        WHERE ' . $where;
        $updateParams = array_merge([$pendingId, $comments, $userId], $params);
        $this->logger->logQuery($selectQuery, $params, 'classes', $module, $username);
        $this->logger->logQuery($updateQuery, $updateParams, 'classes', $module, $username);

        return $this->conn->runTransaction(function (PDO $pdo) use ($selectQuery, $params, $updateQuery, $updateParams) {
            $select = $pdo->prepare($selectQuery);
            $select->execute($params);
            $employeeIds = array_map('intval', $select->fetchAll(PDO::FETCH_COLUMN));
            if (empty($employeeIds)) {
                return [];
            }

            $update = $pdo->prepare($updateQuery);
            $update->execute($updateParams);
            return $employeeIds;
        }, 'Attendance reopened');
    }
}
