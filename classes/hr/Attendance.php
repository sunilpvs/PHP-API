<?php
// Employee attendance: self marking, HR marking, settings, week-off rules, monthly grid and report data.
// Table structures: db_scripts/attendance-management.sql
//
// Day status is resolved in this order (first match wins):
//   NA (outside joining/exit dates) > PH (holiday of the employee's branch) > WO (week-off rule)
//   > L (approved leave from the LMS) > stored attendance (P / A / HD)
//   > A (past day with nothing marked) > NONE (today/future, not marked)
//
// Holiday branch mapping: mas_office_location.state (via tbl_employee.office_location_id)
// is matched with hr_branches.branch_name, then hr_holiday_branch_mapping -> hr_holiday_calendar.

require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/DbController.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/Logger.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/lms/LeaveRequests.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/hr/AttendanceApproval.php';

class Attendance
{
    private $conn;
    private $logger;
    private $leaveRequests;
    private $approval;
    private $holidayCache = [];

    const SELECTABLE_STATUSES = ['P', 'A', 'HD'];
    const DEFAULT_SETTINGS = ['BACKDATE_DAYS' => 60, 'APPROVAL_DAY_OF_MONTH' => 'LAST_DAY', 'APPROVAL_TIME' => '16:00'];

    private static $EMPLOYEE_QUERY = "SELECT emp.id, emp.user_id, 
                emp.old_emp_code, emp.emp_code, ent.entity_name,
                emp.emp_status, emp.attendance_mode,
                emp.office_location_id, loc.name AS office_location, loc.state AS state,
                CONCAT(cont.f_name, ' ', cont.l_name) AS name, cont.email, cont.join_date, cont.exit_date,
                dept.name AS department
            FROM tbl_employee emp
            JOIN tbl_contact cont ON emp.contact_id = cont.id
            JOIN tbl_users emp_user ON emp_user.id = emp.user_id
            JOIN tbl_entity ent ON emp.entity_id = ent.id
            LEFT JOIN tbl_department dept ON cont.department = dept.id
            LEFT JOIN mas_office_location loc ON emp.office_location_id = loc.id";

    public function __construct()
    {
        $this->conn = new DBController();
        $this->leaveRequests = new LeaveRequests();
        $this->approval = new AttendanceApproval();
        $config = parse_ini_file($_SERVER['DOCUMENT_ROOT'] . '/app.ini');
        $debugMode = isset($config['generic']['DEBUG_MODE']) && in_array(strtolower($config['generic']['DEBUG_MODE']), ['1', 'true'], true);
        $logDir = $_SERVER['DOCUMENT_ROOT'] . '/logs';
        $this->logger = new Logger($debugMode, $logDir);
    }

    // ---------- settings ----------

    public function getSettings($module, $username)
    {
        $query = 'SELECT setting_key, setting_value, description FROM tbl_attendance_settings ORDER BY setting_key';
        $this->logger->logQuery($query, [], 'classes', $module, $username);
        return $this->conn->runQuery($query);
    }

    public function getSettingsMap($module, $username)
    {
        $map = self::DEFAULT_SETTINGS;
        foreach ($this->getSettings($module, $username) as $row) {
            if (array_key_exists($row['setting_key'], $map)) {
                if ($row['setting_key'] === 'APPROVAL_TIME') {
                    $map[$row['setting_key']] = (string)$row['setting_value'];
                } elseif ($row['setting_key'] === 'APPROVAL_DAY_OF_MONTH') {
                    $day = strtoupper(trim((string)$row['setting_value']));
                    $map[$row['setting_key']] = $day === 'LAST_DAY' ? 'LAST_DAY' : (int)$day;
                } else {
                    $map[$row['setting_key']] = (int)$row['setting_value'];
                }
            }
        }
        return $map;
    }

    public function updateSetting($key, $value, $updatedBy, $module, $username)
    {
        if (!array_key_exists($key, self::DEFAULT_SETTINGS)) {
            throw new InvalidArgumentException('Unknown setting. Allowed: ' . implode(', ', array_keys(self::DEFAULT_SETTINGS)));
        }
        if ($key === 'APPROVAL_TIME') {
            $value = trim((string)$value);
            if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $value)) {
                throw new InvalidArgumentException('APPROVAL_TIME must be a valid 24-hour time in HH:MM format (IST).');
            }
        } elseif ($key === 'APPROVAL_DAY_OF_MONTH') {
            $value = strtoupper(trim((string)$value));
            if ($value !== 'LAST_DAY') {
                if (!ctype_digit($value) || (int)$value < 1 || (int)$value > 28) {
                    throw new InvalidArgumentException('APPROVAL_DAY_OF_MONTH must be between 1 and 28, or LAST_DAY.');
                }
                $value = (int)$value;
            }
        } else {
            if (!is_numeric($value) || (int)$value != $value) {
                throw new InvalidArgumentException('Setting value must be a whole number.');
            }
            $value = (int)$value;
            $max = 366;
            $min = 0;
            if ($value < $min || $value > $max) {
                throw new InvalidArgumentException("$key must be between $min and $max.");
            }
        }

        $query = 'INSERT INTO tbl_attendance_settings (setting_key, setting_value, updated_by) VALUES (?, ?, ?)
                  ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by)';
        $params = [$key, (string)$value, $updatedBy];
        $this->logger->logQuery($query, $params, 'classes', $module, $username);
        $this->conn->update($query, $params, 'Attendance setting updated');
        return true;
    }

    // ---------- week-off rules ----------

    public function getWeekOffRules($module, $username, $onlyActive = false)
    {
        $query = 'SELECT id, day_of_week, weeks_of_month, is_active FROM tbl_attendance_weekoff_rules'
            . ($onlyActive ? ' WHERE is_active = 1' : '') . ' ORDER BY day_of_week, weeks_of_month';
        $this->logger->logQuery($query, [], 'classes', $module, $username);
        return $this->conn->runQuery($query);
    }

    private function normalizeWeeks($weeks)
    {
        $weeks = strtoupper(trim((string)$weeks));
        if ($weeks === '' || $weeks === 'ALL') {
            return 'ALL';
        }
        $parts = array_map('trim', explode(',', $weeks));
        foreach ($parts as $part) {
            if (!ctype_digit($part) || (int)$part < 1 || (int)$part > 5) {
                throw new InvalidArgumentException("weeks_of_month must be 'ALL' or a comma separated list of 1-5.");
            }
        }
        $parts = array_values(array_unique(array_map('intval', $parts)));
        sort($parts);
        return implode(',', $parts);
    }

    private function validateDayOfWeek($day)
    {
        if (!is_numeric($day) || (int)$day < 1 || (int)$day > 7) {
            throw new InvalidArgumentException('day_of_week must be between 1 (Monday) and 7 (Sunday).');
        }
        return (int)$day;
    }

    public function addWeekOffRule($dayOfWeek, $weeks, $createdBy, $module, $username)
    {
        $dayOfWeek = $this->validateDayOfWeek($dayOfWeek);
        $weeks = $this->normalizeWeeks($weeks);
        $query = 'INSERT INTO tbl_attendance_weekoff_rules (day_of_week, weeks_of_month, created_by) VALUES (?, ?, ?)';
        $params = [$dayOfWeek, $weeks, $createdBy];
        $this->logger->logQuery($query, $params, 'classes', $module, $username);
        return $this->conn->insert($query, $params, 'Week-off rule added');
    }

    public function updateWeekOffRule($id, $dayOfWeek, $weeks, $isActive, $updatedBy, $module, $username)
    {
        $dayOfWeek = $this->validateDayOfWeek($dayOfWeek);
        $weeks = $this->normalizeWeeks($weeks);
        $query = 'UPDATE tbl_attendance_weekoff_rules SET day_of_week = ?, weeks_of_month = ?, is_active = ?, updated_by = ? WHERE id = ?';
        $params = [$dayOfWeek, $weeks, $isActive ? 1 : 0, $updatedBy, $id];
        $this->logger->logQuery($query, $params, 'classes', $module, $username);
        return $this->conn->update($query, $params, 'Week-off rule updated') > 0;
    }

    public function deleteWeekOffRule($id, $module, $username)
    {
        $query = 'DELETE FROM tbl_attendance_weekoff_rules WHERE id = ?';
        $this->logger->logQuery($query, [$id], 'classes', $module, $username);
        return $this->conn->delete($query, [$id], 'Week-off rule deleted') > 0;
    }

    private function isWeekOff(DateTime $date, array $rules)
    {
        $dayOfWeek = (int)$date->format('N');
        $occurrence = (int)ceil((int)$date->format('j') / 7);
        foreach ($rules as $rule) {
            if ((int)$rule['day_of_week'] !== $dayOfWeek) {
                continue;
            }
            if (strtoupper($rule['weeks_of_month']) === 'ALL') {
                return true;
            }
            if (in_array($occurrence, array_map('intval', explode(',', $rule['weeks_of_month'])), true)) {
                return true;
            }
        }
        return false;
    }

    // ---------- employee / holidays / leaves ----------

    public function getEmployeeByUserId($userId, $module, $username)
    {
        $query = self::$EMPLOYEE_QUERY . ' WHERE emp.user_id = ?';
        $this->logger->logQuery($query, [$userId], 'classes', $module, $username);
        $row = $this->conn->runSingle($query, [$userId]);
        return $row ?: null;
    }

    public function getEmployeeById($employeeId, $module, $username)
    {
        $query = self::$EMPLOYEE_QUERY . ' WHERE emp.id = ?';
        $this->logger->logQuery($query, [$employeeId], 'classes', $module, $username);
        $row = $this->conn->runSingle($query, [$employeeId]);
        return $row ?: null;
    }

    // date => holiday name for the branch whose name matches the office location state
    private function getHolidaysForState($state, $start, $end, $module, $username)
    {
        $key = strtolower(trim((string)$state)) . '|' . $start . '|' . $end;
        if (isset($this->holidayCache[$key])) {
            return $this->holidayCache[$key];
        }

        $query = 'SELECT h.holiday_date, h.holiday_name
                  FROM hr_holiday_calendar h
                  INNER JOIN hr_holiday_branch_mapping m ON m.holiday_id = h.holiday_id
                  INNER JOIN hr_branches b ON b.branch_id = m.branch_id
                  WHERE b.is_active = 1 AND LOWER(TRIM(b.branch_name)) = LOWER(TRIM(?))
                    AND h.holiday_date BETWEEN ? AND ?';
        $params = [$state, $start, $end];
        $this->logger->logQuery($query, $params, 'classes', $module, $username);
        $holidays = [];
        foreach ($this->conn->runQuery($query, $params) as $row) {
            $holidays[$row['holiday_date']] = $row['holiday_name'];
        }
        return $this->holidayCache[$key] = $holidays;
    }

    // date => leave type name for the approved, active LMS leaves of the user
    private function getLeaveMap($userId, $start, $end, $module, $username)
    {
        $map = [];
        foreach ($this->leaveRequests->getActiveLeavesByUserId($userId, $module, $username) as $leave) {
            if ($leave['end_date'] < $start || $leave['start_date'] > $end) {
                continue;
            }
            $cursor = new DateTime(max($leave['start_date'], $start));
            $last = new DateTime(min($leave['end_date'], $end));
            for (; $cursor <= $last; $cursor->modify('+1 day')) {
                $map[$cursor->format('Y-m-d')] = $leave['leave_type_name'] ?: 'Leave';
            }
        }
        return $map;
    }

    private function getRecords($employeeId, $start, $end, $module, $username)
    {
        $query = 'SELECT att_date, status, source, remarks FROM tbl_attendance WHERE employee_id = ? AND att_date BETWEEN ? AND ?';
        $params = [$employeeId, $start, $end];
        $this->logger->logQuery($query, $params, 'classes', $module, $username);
        $records = [];
        foreach ($this->conn->runQuery($query, $params) as $row) {
            $records[$row['att_date']] = $row;
        }
        return $records;
    }

    // "Casual Leave" => "CL", "Sick" => "SI"
    private function leaveCode($leaveTypeName)
    {
        $words = preg_split('/\s+/', trim((string)$leaveTypeName), -1, PREG_SPLIT_NO_EMPTY);
        if (count($words) > 1) {
            return strtoupper(implode('', array_map(static fn($w) => $w[0], array_slice($words, 0, 3))));
        }
        return strtoupper(substr($words[0] ?? 'L', 0, 2));
    }

    private function cleanDate($value)
    {
        $value = $value ? substr((string)$value, 0, 10) : null;
        return ($value && strpos($value, '0000') !== 0) ? $value : null;
    }

    // ---------- day resolution ----------

    private function composeDays(array $employee, $start, $end, array $records, array $holidays, array $leaves, array $rules)
    {
        $today = date('Y-m-d');
        $join = $this->cleanDate($employee['join_date'] ?? null);
        $exit = $this->cleanDate($employee['exit_date'] ?? null);
        $days = [];

        $cursor = new DateTime($start);
        $last = new DateTime($end);
        for (; $cursor <= $last; $cursor->modify('+1 day')) {
            $date = $cursor->format('Y-m-d');
            $day = [
                'date' => $date, 'weekday' => $cursor->format('D'), 'status' => 'NONE', 'code' => '',
                'label' => null, 'source' => null, 'locked' => false, 'lock_reason' => null, 'remarks' => null,
            ];

            if (($join && $date < $join) || ($exit && $date > $exit)) {
                $day = array_merge($day, ['status' => 'NA', 'code' => '-', 'locked' => true, 'source' => 'SYSTEM',
                    'lock_reason' => 'Outside the employment period.']);
            } elseif (isset($holidays[$date])) {
                $day = array_merge($day, ['status' => 'PH', 'code' => 'PH', 'label' => $holidays[$date], 'locked' => true,
                    'source' => 'HOLIDAY', 'lock_reason' => 'Public holiday: ' . $holidays[$date] . '.']);
            } elseif ($this->isWeekOff($cursor, $rules)) {
                $day = array_merge($day, ['status' => 'WO', 'code' => 'WO', 'locked' => true, 'source' => 'WEEK_OFF',
                    'lock_reason' => 'Week off.']);
            } elseif (isset($leaves[$date])) {
                $day = array_merge($day, ['status' => 'L', 'code' => $this->leaveCode($leaves[$date]), 'label' => $leaves[$date],
                    'locked' => true, 'source' => 'LEAVE', 'lock_reason' => 'On approved leave: ' . $leaves[$date] . '.']);
            } elseif (isset($records[$date])) {
                $day = array_merge($day, ['status' => $records[$date]['status'], 'code' => $records[$date]['status'],
                    'source' => $records[$date]['source'], 'remarks' => $records[$date]['remarks']]);
            } elseif ($date < $today) {
                $day = array_merge($day, ['status' => 'A', 'code' => 'A', 'source' => 'AUTO']);
            }
            $days[$date] = $day;
        }
        return $days;
    }

    private function summarize(array $days)
    {
        $counts = ['present' => 0, 'half_day' => 0, 'absent' => 0, 'leave' => 0, 'holiday' => 0, 'week_off' => 0, 'not_marked' => 0];
        $map = ['P' => 'present', 'HD' => 'half_day', 'A' => 'absent', 'L' => 'leave', 'PH' => 'holiday', 'WO' => 'week_off', 'NONE' => 'not_marked'];
        foreach ($days as $day) {
            if (isset($map[$day['status']])) {
                $counts[$map[$day['status']]]++;
            }
        }
        $counts['paid_days'] = $counts['present'] + 0.5 * $counts['half_day'] + $counts['leave'] + $counts['holiday'] + $counts['week_off'];
        $counts['lop_days'] = $counts['absent'] + 0.5 * $counts['half_day'];
        return $counts;
    }

    private function getBlockReason(array $day, $source, array $employee, $approvalStatus, array $settings)
    {
        if ($day['date'] > date('Y-m-d')) {
            return 'Attendance cannot be marked for a future date.';
        }
        if ($day['locked']) {
            return $day['lock_reason'];
        }
        if ($approvalStatus === 'A') {
            return 'Attendance for this month is already approved by the manager.';
        }
        if ($source === 'SELF') {
            if ($employee['attendance_mode'] !== 'SELF') {
                return 'Attendance for this employee is maintained by HR.';
            }
            $earliest = date('Y-m-d', strtotime('-' . (int)$settings['BACKDATE_DAYS'] . ' days'));
            if ($day['date'] < $earliest) {
                return 'Attendance can only be modified for the last ' . (int)$settings['BACKDATE_DAYS'] . ' days.';
            }
        }
        return null;
    }

    public function getMonthAttendance(array $employee, $year, $month, $module, $username)
    {
        $start = sprintf('%04d-%02d-01', $year, $month);
        $end = date('Y-m-t', strtotime($start));

        $rules = $this->getWeekOffRules($module, $username, true);
        $days = $this->composeDays(
            $employee, $start, $end,
            $this->getRecords($employee['id'], $start, $end, $module, $username),
            $this->getHolidaysForState($employee['state'] ?? '', $start, $end, $module, $username),
            $this->getLeaveMap($employee['user_id'], $start, $end, $module, $username),
            $rules
        );

        $settings = $this->getSettingsMap($module, $username);
        $approval = $this->approval->getApproval($employee['id'], $year, $month, $module, $username);
        $approvalStatus = $approval['status_code'] ?? 'P';
        $isActive = (int)$employee['emp_status'] === 1;
        $payslipLocked = PayrollInputGuard::isMonthLocked($this->conn, (int)$employee['id'], $start);

        foreach ($days as &$day) {
            $selfReason = $isActive ? $this->getBlockReason($day, 'SELF', $employee, $approvalStatus, $settings) : 'Employee is not active.';
            $hrReason = $isActive ? $this->getBlockReason($day, 'HR', $employee, $approvalStatus, $settings) : 'Employee is not active.';
            if ($payslipLocked) {
                $selfReason = $hrReason = 'Unlock the employee payslip for ' . $start . ' before changing attendance.';
            }
            $day['can_mark'] = $selfReason === null;
            $day['hr_can_mark'] = $hrReason === null;
            $day['block_reason'] = $selfReason;
        }
        unset($day);

        return [
            'employee' => [
                'id' => (int)$employee['id'], 'emp_code' => $employee['emp_code'], 'name' => $employee['name'],
                'attendance_mode' => $employee['attendance_mode'], 'office_location' => $employee['office_location'],
                'state' => $employee['state'],
            ],
            'year' => (int)$year,
            'month' => (int)$month,
            'payslip_locked' => $payslipLocked,
            'settings' => $settings,
            'approval' => $approval ? [
                'id' => (int)$approval['id'],
                'status_id' => (int)$approval['status_id'],
                'status_code' => $approval['status_code'],
                'status' => $approval['status_name'],
                'approver_name' => $approval['approver_name'],
                'approver_email' => $approval['approver_email'], 'manager_comments' => $approval['manager_comments'],
                'actioned_at' => $approval['actioned_at'],
                'approvable_from' => $this->approval->getApprovableFrom($year, $month, $settings['APPROVAL_DAY_OF_MONTH']),
                'approvable_at' => $this->approval->getApprovableAt($year, $month, $settings['APPROVAL_DAY_OF_MONTH'], $settings['APPROVAL_TIME'])->format('Y-m-d\TH:i:sP'),
            ] : null,
            'summary' => $this->summarize($days),
            'days' => array_values($days),
        ];
    }

    // ---------- marking ----------

    private function validateDate($date)
    {
        $parsed = DateTime::createFromFormat('Y-m-d', (string)$date);
        if (!$parsed || $parsed->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException('Invalid date. Use YYYY-MM-DD.');
        }
        return $parsed;
    }

    private function validateStatusAndRemarks($status, $remarks)
    {
        $status = strtoupper(trim((string)$status));
        if (!in_array($status, self::SELECTABLE_STATUSES, true)) {
            throw new InvalidArgumentException('Invalid status. Allowed: ' . implode(', ', self::SELECTABLE_STATUSES));
        }
        $remarks = $remarks === null ? null : trim((string)$remarks);
        if ($remarks !== null && strlen($remarks) > 255) {
            throw new InvalidArgumentException('Remarks cannot exceed 255 characters.');
        }
        return [$status, $remarks];
    }

    // $source is SELF (employee marking own attendance) or HR.
    public function markAttendance(array $employee, $date, $status, $source, $markedBy, $remarks, $authToken, $module, $username)
    {
        [$status, $remarks] = $this->validateStatusAndRemarks($status, $remarks);
        $parsed = $this->validateDate($date);
        $lock = PayrollInputGuard::acquireEmployeeLock($this->conn, (int)$employee['id']);
        try {
            PayrollInputGuard::assertMonthOpen($this->conn, (int)$employee['id'], $parsed->format('Y-m-01'), 'attendance');
            return $this->markAttendanceUnlocked($employee, $date, $status, $source, $markedBy, $remarks, $authToken, $module, $username, $parsed);
        } finally {
            PayrollInputGuard::releaseEmployeeLock($this->conn, $lock);
        }
    }

    private function markAttendanceUnlocked(array $employee, $date, $status, $source, $markedBy, $remarks, $authToken, $module, $username, DateTime $parsed)
    {
        $year = (int)$parsed->format('Y');
        $month = (int)$parsed->format('n');

        $monthData = $this->getMonthAttendance($employee, $year, $month, $module, $username);
        $flag = $source === 'SELF' ? 'can_mark' : 'hr_can_mark';
        $day = $monthData['days'][(int)$parsed->format('j') - 1];
        if (!$day[$flag]) {
            $reason = (int)$employee['emp_status'] !== 1 ? 'Employee is not active.'
                : $this->getBlockReason($day, $source, $employee, $monthData['approval']['status_code'] ?? 'P', $monthData['settings']);
            throw new InvalidArgumentException($reason ?: 'Attendance cannot be modified for this date.');
        }

        $oldStatus = in_array($day['status'], self::SELECTABLE_STATUSES, true) ? $day['status'] : null;
        $existing = $this->conn->runSingle('SELECT id FROM tbl_attendance WHERE employee_id = ? AND att_date = ?', [$employee['id'], $date]);
        if ($existing) {
            $query = 'UPDATE tbl_attendance SET status = ?, source = ?, remarks = ?, updated_by = ? WHERE id = ?';
            $params = [$status, $source, $remarks, $markedBy, $existing['id']];
            $this->logger->logQuery($query, $params, 'classes', $module, $username);
            $this->conn->update($query, $params, 'Attendance updated');
        } else {
            $query = 'INSERT INTO tbl_attendance (employee_id, att_date, status, source, remarks, marked_by) VALUES (?, ?, ?, ?, ?, ?)';
            $params = [$employee['id'], $date, $status, $source, $remarks, $markedBy];
            $this->logger->logQuery($query, $params, 'classes', $module, $username);
            $this->conn->insert($query, $params, 'Attendance marked');
        }

        $query = 'INSERT INTO tbl_attendance_audit (employee_id, att_date, old_status, new_status, source, remarks, changed_by)
                  VALUES (?, ?, ?, ?, ?, ?, ?)';
        $params = [$employee['id'], $date, $oldStatus, $status, $source, $remarks, $markedBy];
        $this->logger->logQuery($query, $params, 'classes', $module, $username);
        $this->conn->insert($query, $params, 'Attendance audit');

        $this->approval->ensureApproval($employee, $year, $month, $authToken, $markedBy, $module, $username);

        return ['date' => $date, 'status' => $status, 'source' => $source];
    }

    // HR bulk marking for a date range; locked/blocked days are skipped and reported.
    public function markRange(array $employee, $fromDate, $toDate, $status, $markedBy, $remarks, $authToken, $module, $username)
    {
        $this->validateStatusAndRemarks($status, $remarks);
        $from = $this->validateDate($fromDate);
        $to = $this->validateDate($toDate);
        if ($to < $from) {
            throw new InvalidArgumentException('to_date cannot be before from_date.');
        }
        if ($from->diff($to)->days > 61) {
            throw new InvalidArgumentException('A maximum of 62 days can be updated at once.');
        }

        $applied = [];
        $skipped = [];
        for ($cursor = clone $from; $cursor <= $to; $cursor->modify('+1 day')) {
            $date = $cursor->format('Y-m-d');
            try {
                $this->markAttendance($employee, $date, $status, 'HR', $markedBy, $remarks, $authToken, $module, $username);
                $applied[] = $date;
            } catch (PayrollInputLockedException $e) {
                $skipped[] = ['date' => $date, 'reason' => $e->getMessage()];
            } catch (InvalidArgumentException $e) {
                $skipped[] = ['date' => $date, 'reason' => $e->getMessage()];
            }
        }
        return ['applied_dates' => $applied, 'skipped_dates' => $skipped];
    }

    // ---------- HR grid / report ----------

    // $filters: office_location_id, attendance_mode, entity_id, manager_email
    public function getMonthlyGrid($year, $month, array $filters, $module, $username)
    {
        $start = sprintf('%04d-%02d-01', $year, $month);
        $end = date('Y-m-t', strtotime($start));

        $query = self::$EMPLOYEE_QUERY . ' WHERE (cont.join_date IS NULL OR cont.join_date <= ?)
                  AND (cont.exit_date IS NULL OR cont.exit_date >= ?)';
        $params = [$end, $start];
        if (!empty($filters['office_location_id'])) {
            $query .= ' AND emp.office_location_id = ?';
            $params[] = (int)$filters['office_location_id'];
        }
        if (!empty($filters['attendance_mode'])) {
            $query .= ' AND emp.attendance_mode = ?';
            $params[] = $filters['attendance_mode'];
        }
        if (!empty($filters['entity_id'])) {
            $query .= ' AND emp.entity_id = ?';
            $params[] = (int)$filters['entity_id'];
        }
        if (!empty($filters['manager_email'])) {
            $query .= ' AND (
                LOWER(emp_user.manager_email) = LOWER(?)
                OR EXISTS (
                    SELECT 1
                    FROM tbl_attendance_approval manager_approval
                    WHERE manager_approval.employee_id = emp.id
                      AND manager_approval.year = ?
                      AND manager_approval.month = ?
                      AND LOWER(manager_approval.approver_email) = LOWER(?)
                )
            )';
            $managerEmail = trim((string)$filters['manager_email']);
            array_push($params, $managerEmail, (int)$year, (int)$month, $managerEmail);
        }
        $query .= ' ORDER BY emp.emp_code';
        $this->logger->logQuery($query, $params, 'classes', $module, $username);
        $employees = $this->conn->runQuery($query, $params);
        if (empty($employees)) {
            return [];
        }

        $recordQuery = 'SELECT employee_id, att_date, status, source, remarks FROM tbl_attendance WHERE att_date BETWEEN ? AND ?';
        $this->logger->logQuery($recordQuery, [$start, $end], 'classes', $module, $username);
        $recordsByEmployee = [];
        foreach ($this->conn->runQuery($recordQuery, [$start, $end]) as $row) {
            $recordsByEmployee[(int)$row['employee_id']][$row['att_date']] = $row;
        }

        $rules = $this->getWeekOffRules($module, $username, true);
        $approvals = $this->approval->getApprovalStatusMap($year, $month, $module, $username);
        $lockedPayslips = [];
        foreach ($this->conn->runQuery(
            "SELECT employee_id FROM hr_payslip WHERE payroll_period = ? AND status = 'LOCKED'",
            [$start]
        ) as $lockedPayslip) {
            $lockedPayslips[(int)$lockedPayslip['employee_id']] = true;
        }

        $grid = [];
        foreach ($employees as $employee) {
            $days = $this->composeDays(
                $employee, $start, $end,
                $recordsByEmployee[(int)$employee['id']] ?? [],
                $this->getHolidaysForState($employee['state'] ?? '', $start, $end, $module, $username),
                $this->getLeaveMap($employee['user_id'], $start, $end, $module, $username),
                $rules
            );
            $grid[] = [
                'employee_id' => (int)$employee['id'],
                'payslip_locked' => isset($lockedPayslips[(int)$employee['id']]),
                'emp_code' => $employee['emp_code'],
                'old_emp_code' => $employee['old_emp_code'],
                'entity_name' => $employee['entity_name'],
                'name' => $employee['name'],
                'department' => $employee['department'],
                'office_location' => $employee['office_location'],
                'attendance_mode' => $employee['attendance_mode'],
                'approval_status_id' => isset($approvals[(int)$employee['id']]) ? $approvals[(int)$employee['id']]['status_id'] : null,
                'approval_status_code' => isset($approvals[(int)$employee['id']]) ? $approvals[(int)$employee['id']]['status_code'] : null,
                'approval_status' => isset($approvals[(int)$employee['id']]) ? $approvals[(int)$employee['id']]['status'] : 'Not Started',
                'summary' => $this->summarize($days),
                'days' => array_column(array_values($days), 'code', 'date'),
            ];
        }
        return $grid;
    }

    // Flat rows (one per employee, one column per day) for ExportExcelHelper.
    public function getReportRows($year, $month, array $filters, $module, $username)
    {
        $rows = [];
        foreach ($this->getMonthlyGrid($year, $month, $filters, $module, $username) as $item) {
            $row = [
                'Emp Code' => $item['emp_code'],
                'Name' => $item['name'],
                'Department' => $item['department'],
                'Office Location' => $item['office_location'],
                'Attendance Mode' => $item['attendance_mode'],
            ];
            foreach ($item['days'] as $date => $code) {
                $row[substr($date, 8, 2)] = $code;
            }
            $s = $item['summary'];
            $row['Present'] = $s['present'];
            $row['Half Day'] = $s['half_day'];
            $row['Absent'] = $s['absent'];
            $row['Leave'] = $s['leave'];
            $row['Public Holiday'] = $s['holiday'];
            $row['Week Off'] = $s['week_off'];
            $row['Paid Days'] = $s['paid_days'];
            $row['LOP Days'] = $s['lop_days'];
            $row['Approval Status ID'] = $item['approval_status_id'];
            $row['Approval Status Code'] = $item['approval_status_code'];
            $row['Approval Status'] = $item['approval_status'];
            $rows[] = $row;
        }
        return $rows;
    }
}
