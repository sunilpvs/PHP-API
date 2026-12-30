<?php

require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/DbController.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/Logger.php';

class LeaveReports
{
    private $conn;
    private $logger;
    private $weekendDays = ['Saturday'];
    private $weekendWeeks = [1, 2, 3, 4, 5];

    public function __construct()
    {
        $this->conn = new DBController();
        $config = parse_ini_file($_SERVER['DOCUMENT_ROOT'] . '/app.ini', true);
        $debugMode = isset($config['generic']['DEBUG_MODE']) && in_array(strtolower($config['generic']['DEBUG_MODE']), ['1', 'true'], true);
        $this->logger = new Logger($debugMode, $_SERVER['DOCUMENT_ROOT'] . '/logs');
        $this->weekendDays = array_map('trim', explode(',', $config['excluded-weekends']['days'] ?? 'Saturday'));
        $this->weekendWeeks = array_map('intval', array_map('trim', explode(',', $config['excluded-weekends']['weeks'] ?? '1,2,3,4,5')));
    }

    public function validateDateRange($fromDate, $toDate)
    {
        $from = $this->parseDate($fromDate);
        $to = $this->parseDate($toDate);
        if (!$from || !$to) {
            throw new InvalidArgumentException('from_date and to_date are required and must use YYYY-MM-DD format.');
        }
        if ($from > $to) {
            throw new InvalidArgumentException('from_date cannot be after to_date.');
        }

        return [$from->format('Y-m-d'), $to->format('Y-m-d')];
    }

    private function parseDate($value)
    {
        if (!is_string($value)) {
            return false;
        }
        $date = DateTime::createFromFormat('!Y-m-d', $value);
        $errors = DateTime::getLastErrors();
        if (!$date || ($errors && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) || $date->format('Y-m-d') !== $value) {
            return false;
        }
        return $date;
    }

    private function getEmployees(
        $activeOnly,
        $module,
        $username,
        $search = null,
        $limit = null,
        $offset = null,
        $managerEmail = null
    )
    {
        $query = 'SELECT e.user_id AS employee_id, u.email AS employee_email,
                         TRIM(CONCAT_WS(" ", NULLIF(c.f_name, ""), NULLIF(c.l_name, ""))) AS employee_name,
                         e.old_emp_code AS old_employee_code, e.emp_code AS new_employee_code
                  FROM tbl_employee e
                  LEFT JOIN tbl_users u ON u.id = e.user_id
                  LEFT JOIN tbl_contact c ON c.id = e.contact_id';
        $params = [];
        if ($activeOnly) {
            $query .= ' WHERE e.emp_status = 1';
        } else {
            $query .= ' WHERE 1 = 1';
        }
        if ($managerEmail !== null) {
            $query .= ' AND LOWER(u.manager_email) = LOWER(?)';
            $params[] = $managerEmail;
        }
        if ($search !== null) {
            $query .= ' AND (CONCAT_WS(" ", c.f_name, c.l_name) LIKE ?
                            OR e.old_emp_code LIKE ? OR e.emp_code LIKE ?)';
            $searchTerm = '%' . $search . '%';
            array_push($params, $searchTerm, $searchTerm, $searchTerm);
        }
        $query .= ' ORDER BY employee_name, e.emp_code';
        if ($limit !== null) {
            $query .= ' LIMIT ' . (int)$limit . ' OFFSET ' . (int)$offset;
        }
        $this->logger->logQuery($query, $params, 'classes', $module, $username);
        return $this->conn->runQuery($query, $params);
    }

    private function countMatchingEmployees($search, $activeOnly, $module, $username, $managerEmail = null)
    {
        $query = 'SELECT COUNT(*) AS total
                  FROM tbl_employee e
                  LEFT JOIN tbl_users u ON u.id = e.user_id
                  LEFT JOIN tbl_contact c ON c.id = e.contact_id
                  WHERE (CONCAT_WS(" ", c.f_name, c.l_name) LIKE ?
                         OR e.old_emp_code LIKE ? OR e.emp_code LIKE ?)';
        if ($activeOnly) {
            $query .= ' AND e.emp_status = 1';
        }
        $searchTerm = '%' . $search . '%';
        $params = [$searchTerm, $searchTerm, $searchTerm];
        if ($managerEmail !== null) {
            $query .= ' AND LOWER(u.manager_email) = LOWER(?)';
            $params[] = $managerEmail;
        }
        $this->logger->logQuery($query, $params, 'classes', $module, $username);
        $result = $this->conn->runSingle($query, $params);
        return (int)($result['total'] ?? 0);
    }

    private function getLeaveTypes($year, $module, $username, $annualOnly = false)
    {
        $query = 'SELECT lt.id, lt.leave_type_name, lp.annual_quota
                  FROM tbl_leave_types lt
                  LEFT JOIN tbl_leave_policy lp ON lp.leave_type = lt.id AND lp.year = ?
                  ORDER BY lt.id';
        $this->logger->logQuery($query, [$year], 'classes', $module, $username);
        $types = $this->conn->runQuery($query, [$year]);
        $result = [];
        foreach ($types as $type) {
            $code = $this->getLeaveTypeCode($type['leave_type_name']);
            if ($annualOnly && $type['annual_quota'] === null && !in_array($code, ['CL', 'SL'], true)) {
                continue;
            }
            $type['report_code'] = $code;
            $type['entitlement'] = in_array($code, ['CL', 'SL'], true)
                ? 12
                : ($type['annual_quota'] === null ? 0 : (float)$type['annual_quota']);
            $result[] = $type;
        }
        return $result;
    }

    private function getLeaveTypeCode($name)
    {
        $normalized = strtoupper(preg_replace('/[^A-Z0-9]/', '', (string)$name));
        $aliases = [
            'CL' => ['CL', 'CASUAL', 'CASUALLEAVE', 'CASUALLEAVECL'],
            'SL' => ['SL', 'SICK', 'SICKLEAVE', 'SICKLEAVESL', 'MEDICAL', 'MEDICALLEAVE', 'MEDICALLEAVESL'],
            'AL' => ['AL', 'ANNUAL', 'ANNUALLEAVE', 'ANNUALLEAVEAL'],
            'ML' => ['ML', 'MATERNITY', 'MATERNITYLEAVE', 'MATERNITYLEAVEML'],
            'PL' => ['PL', 'PATERNITY', 'PATERNITYLEAVE', 'PATERNITYLEAVEPL'],
            'BL' => ['BL', 'BEREAVEMENT', 'BEREAVEMENTLEAVE', 'BEREAVEMENTLEAVEBL']
        ];
        foreach ($aliases as $code => $names) {
            if (in_array($normalized, $names, true)) {
                return $code;
            }
        }
        return trim((string)$name);
    }

    private function getUniqueReportCodes(array $types)
    {
        $codes = [];
        foreach ($types as $type) {
            if (!in_array($type['report_code'], $codes, true)) {
                $codes[] = $type['report_code'];
            }
        }
        return $codes;
    }

    private function getHolidayDates($fromDate, $toDate, $module, $username)
    {
        $query = 'SELECT DISTINCT holiday_date FROM hr_holiday_calendar WHERE holiday_date BETWEEN ? AND ?';
        $params = [$fromDate, $toDate];
        $this->logger->logQuery($query, $params, 'classes', $module, $username);
        $holidays = [];
        foreach ($this->conn->runQuery($query, $params) as $holiday) {
            $holidays[$holiday['holiday_date']] = true;
        }
        return $holidays;
    }

    private function countWorkingDays($fromDate, $toDate, array $holidays)
    {
        $from = new DateTime($fromDate);
        $to = new DateTime($toDate);
        $days = 0;
        while ($from <= $to) {
            $weekday = $from->format('l');
            $isWeekend = $weekday === 'Sunday';
            if ($weekday === 'Saturday' && in_array('Saturday', $this->weekendDays, true)) {
                $occurrence = (int)ceil((int)$from->format('j') / 7);
                $isWeekend = in_array($occurrence, $this->weekendWeeks, true);
            } elseif ($weekday !== 'Saturday' && in_array($weekday, $this->weekendDays, true)) {
                $isWeekend = true;
            }
            if (!$isWeekend && !isset($holidays[$from->format('Y-m-d')])) {
                $days++;
            }
            $from->modify('+1 day');
        }
        return $days;
    }

    private function countLeaveDays(array $leave, $fromDate, $toDate, array $holidays)
    {
        $periodFrom = max($leave['start_date'], $fromDate);
        $periodTo = min($leave['end_date'], $toDate);
        if ($periodFrom > $periodTo) {
            return 0;
        }
        if ($leave['start_date'] >= $fromDate && $leave['end_date'] <= $toDate
            && $leave['planned_leave_days'] !== null) {
            return (float)$leave['planned_leave_days'];
        }
        if (in_array($leave['report_code'], ['ML', 'BL'], true)) {
            return (new DateTime($periodFrom))->diff(new DateTime($periodTo))->days + 1;
        }
        return $this->countWorkingDays($periodFrom, $periodTo, $holidays);
    }

    public function getLeaveTakenReport(
        $fromDate,
        $toDate,
        $module,
        $username,
        $employeeSearch = null,
        $limit = null,
        $offset = null,
        $managerEmail = null
    )
    {
        [$fromDate, $toDate] = $this->validateDateRange($fromDate, $toDate);
        $employees = $this->getEmployees(
            false,
            $module,
            $username,
            $employeeSearch,
            $limit,
            $offset,
            $managerEmail
        );
        $types = $this->getLeaveTypes((int)substr($toDate, 0, 4), $module, $username);
        $codes = $this->getUniqueReportCodes($types);
        $headers = ['From Date', 'To Date', 'Employee Name', 'Email', 'Old Employee Code', 'New Employee Code'];
        $headers = array_merge($headers, $codes);

        $rows = [];
        $employeeRows = [];
        foreach ($employees as $employee) {
            $row = [
                'employee_id' => (int)$employee['employee_id'],
                'From Date' => $fromDate,
                'To Date' => $toDate,
                'Employee Name' => $employee['employee_name'],
                'Email' => $employee['employee_email'],
                'Old Employee Code' => $employee['old_employee_code'],
                'New Employee Code' => $employee['new_employee_code']
            ];
            foreach ($codes as $code) {
                $row[$code] = 0;
            }
            $rows[] = $row;
            $employeeRows[(int)$employee['employee_id']] = count($rows) - 1;
        }

        if (!$employees || !$types) {
            return ['headers' => $headers, 'rows' => $rows];
        }

        $typeCodes = [];
        foreach ($types as $type) {
            $typeCodes[(int)$type['id']] = $type['report_code'];
        }
        $query = 'SELECT lr.user_id, lr.leave_type, lr.start_date, lr.end_date,
                         lr.planned_leave_days, lt.leave_type_name
                  FROM tbl_leave_requests lr
                  INNER JOIN tbl_employee e ON e.user_id = lr.user_id
                  INNER JOIN tbl_leave_types lt ON lt.id = lr.leave_type
                  WHERE lr.status = 17 AND lr.is_active = 1
                    AND lr.start_date <= ? AND lr.end_date >= ?';
        $params = [$toDate, $fromDate];
        if ($employeeSearch !== null) {
            $employeeIds = array_keys($employeeRows);
            if (!$employeeIds) {
                return ['headers' => $headers, 'rows' => $rows];
            }
            $placeholders = implode(',', array_fill(0, count($employeeIds), '?'));
            $query .= ' AND lr.user_id IN (' . $placeholders . ')';
            $params = array_merge($params, $employeeIds);
        }
        $query .= ' ORDER BY lr.user_id, lr.start_date, lr.id';
        $this->logger->logQuery($query, $params, 'classes', $module, $username);
        $requests = $this->conn->runQuery($query, $params);
        $holidays = $this->getHolidayDates($fromDate, $toDate, $module, $username);

        foreach ($requests as $request) {
            $employeeId = (int)$request['user_id'];
            $typeId = (int)$request['leave_type'];
            if (!isset($employeeRows[$employeeId], $typeCodes[$typeId])) {
                continue;
            }
            $request['report_code'] = $typeCodes[$typeId];
            $index = $employeeRows[$employeeId];
            $rows[$index][$request['report_code']] += $this->countLeaveDays($request, $fromDate, $toDate, $holidays);
        }

        return ['headers' => $headers, 'rows' => $rows];
    }

    public function getIndividualEmployeeLeaveTaken(
        $fromDate,
        $toDate,
        $search,
        $page,
        $limit,
        $module,
        $username,
        $managerEmail = null
    )
    {
        [$fromDate, $toDate] = $this->validateDateRange($fromDate, $toDate);
        if (!is_string($search) || trim($search) === '') {
            throw new InvalidArgumentException('search is required. Search by employee name, old employee code, or new employee code.');
        }
        $search = trim($search);
        $page = max(1, (int)$page);
        $limit = min(100, max(1, (int)$limit));
        $offset = ($page - 1) * $limit;
        $total = $this->countMatchingEmployees($search, false, $module, $username, $managerEmail);
        $report = $this->getLeaveTakenReport(
            $fromDate,
            $toDate,
            $module,
            $username,
            $search,
            $limit,
            $offset,
            $managerEmail
        );
        $data = [];
        foreach ($report['rows'] as $row) {
            $employee = [
                'employee_id' => $row['employee_id'] ?? null,
                'employee_name' => $row['Employee Name'] ?? null,
                'email' => $row['Email'] ?? null,
                'old_employee_code' => $row['Old Employee Code'] ?? null,
                'new_employee_code' => $row['New Employee Code'] ?? null,
                'leaves_taken' => []
            ];
            foreach ($report['headers'] as $header) {
                if (in_array($header, ['From Date', 'To Date', 'Employee Name', 'Email', 'Old Employee Code', 'New Employee Code'], true)) {
                    continue;
                }
                $employee['leaves_taken'][] = [
                    'leave_type' => $header,
                    'days' => (float)($row[$header] ?? 0)
                ];
            }
            $data[] = $employee;
        }

        return [
            'from_date' => $fromDate,
            'to_date' => $toDate,
            'search' => $search,
            'pagination' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
                'total_pages' => (int)ceil($total / $limit)
            ],
            'data' => $data
        ];
    }

    public function getLeaveBalanceReport(
        $fromDate,
        $toDate,
        $module,
        $username,
        $employeeSearch = null,
        $limit = null,
        $offset = null,
        $managerEmail = null
    )
    {
        [$fromDate, $toDate] = $this->validateDateRange($fromDate, $toDate);
        $year = (int)substr($toDate, 0, 4);
        $yearStart = sprintf('%04d-01-01', $year);
        $employees = $this->getEmployees(
            true,
            $module,
            $username,
            $employeeSearch,
            $limit,
            $offset,
            $managerEmail
        );
        $types = $this->getLeaveTypes($year, $module, $username, true);
        $codes = $this->getUniqueReportCodes($types);
        $headers = ['From Date', 'To Date', 'Balance As Of', 'Calendar Year', 'Employee Name', 'Email', 'Old Employee Code', 'New Employee Code'];
        foreach ($codes as $code) {
            $headers[] = $code . ' Entitlement';
            $headers[] = $code . ' Used';
            $headers[] = $code . ' Remaining';
        }

        $rows = [];
        $employeeRows = [];
        foreach ($employees as $employee) {
            $row = [
                'employee_id' => (int)$employee['employee_id'],
                'From Date' => $fromDate,
                'To Date' => $toDate,
                'Balance As Of' => $toDate,
                'Calendar Year' => $year,
                'Employee Name' => $employee['employee_name'],
                'Email' => $employee['employee_email'],
                'Old Employee Code' => $employee['old_employee_code'],
                'New Employee Code' => $employee['new_employee_code']
            ];
            foreach ($codes as $code) {
                $row[$code . ' Entitlement'] = 0;
                $row[$code . ' Used'] = 0;
                $row[$code . ' Remaining'] = 0;
            }
            $rows[] = $row;
            $employeeRows[(int)$employee['employee_id']] = count($rows) - 1;
        }

        if (!$employees || !$types) {
            return ['headers' => $headers, 'rows' => $rows];
        }

        $typeById = [];
        $employeeIds = array_keys($employeeRows);
        if (!$employeeIds) {
            return ['headers' => $headers, 'rows' => $rows];
        }
        foreach ($types as $type) {
            $typeById[(int)$type['id']] = $type;
            foreach ($rows as &$row) {
                $code = $type['report_code'];
                $row[$code . ' Entitlement'] += (float)$type['entitlement'];
                $row[$code . ' Remaining'] += (float)$type['entitlement'];
            }
            unset($row);
        }

        $query = 'SELECT lr.user_id, lr.leave_type, lr.start_date, lr.end_date,
                         lr.planned_leave_days, lr.status
                  FROM tbl_leave_requests lr
                  INNER JOIN tbl_employee e ON e.user_id = lr.user_id
                  WHERE lr.status IN (16, 17) AND lr.is_active = 1
                    AND lr.start_date <= ? AND lr.end_date >= ?';
        $params = [$toDate, $yearStart];
        if ($employeeSearch !== null) {
            $placeholders = implode(',', array_fill(0, count($employeeIds), '?'));
            $query .= ' AND lr.user_id IN (' . $placeholders . ')';
            $params = array_merge($params, $employeeIds);
        }
        $this->logger->logQuery($query, $params, 'classes', $module, $username);
        $requests = $this->conn->runQuery($query, $params);
        $holidays = $this->getHolidayDates($yearStart, $toDate, $module, $username);

        foreach ($requests as $request) {
            $employeeId = (int)$request['user_id'];
            $typeId = (int)$request['leave_type'];
            if (!isset($employeeRows[$employeeId], $typeById[$typeId])) {
                continue;
            }
            $type = $typeById[$typeId];
            if ((int)$request['status'] !== 17 && !in_array($type['report_code'], ['CL', 'SL'], true)) {
                continue;
            }
            $request['report_code'] = $type['report_code'];
            $used = $this->countLeaveDays($request, $yearStart, $toDate, $holidays);
            $index = $employeeRows[$employeeId];
            $usedColumn = $type['report_code'] . ' Used';
            $remainingColumn = $type['report_code'] . ' Remaining';
            $rows[$index][$usedColumn] += $used;
            $rows[$index][$remainingColumn] = max(0, $rows[$index][$remainingColumn] - $used);
        }

        return ['headers' => $headers, 'rows' => $rows];
    }

    public function getIndividualEmployeeBalances(
        $fromDate,
        $toDate,
        $search,
        $page,
        $limit,
        $module,
        $username,
        $managerEmail = null
    )
    {
        [$fromDate, $toDate] = $this->validateDateRange($fromDate, $toDate);
        if (!is_string($search) || trim($search) === '') {
            throw new InvalidArgumentException('search is required. Search by employee name, old employee code, or new employee code.');
        }
        $search = trim($search);
        $page = max(1, (int)$page);
        $limit = min(100, max(1, (int)$limit));
        $offset = ($page - 1) * $limit;
        $total = $this->countMatchingEmployees($search, true, $module, $username, $managerEmail);
        $report = $this->getLeaveBalanceReport(
            $fromDate,
            $toDate,
            $module,
            $username,
            $search,
            $limit,
            $offset,
            $managerEmail
        );
        $year = (int)substr($toDate, 0, 4);
        $data = [];
        foreach ($report['rows'] as $row) {
            $employee = [
                'employee_id' => $row['employee_id'] ?? null,
                'employee_name' => $row['Employee Name'] ?? null,
                'email' => $row['Email'] ?? null,
                'old_employee_code' => $row['Old Employee Code'] ?? null,
                'new_employee_code' => $row['New Employee Code'] ?? null
            ];
            $employee['balances'] = [];
            foreach ($report['headers'] as $header) {
                if (preg_match('/^(.+) Entitlement$/', $header, $matches)) {
                    $code = $matches[1];
                    $employee['balances'][] = [
                        'leave_type' => $code,
                        'entitlement' => (float)($row[$code . ' Entitlement'] ?? 0),
                        'used' => (float)($row[$code . ' Used'] ?? 0),
                        'remaining' => (float)($row[$code . ' Remaining'] ?? 0)
                    ];
                }
            }
            $data[] = $employee;
        }

        return [
            'from_date' => $fromDate,
            'to_date' => $toDate,
            'balance_as_of' => $toDate,
            'calendar_year' => $year,
            'search' => $search,
            'pagination' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
                'total_pages' => (int)ceil($total / $limit)
            ],
            'data' => $data
        ];
    }
}
