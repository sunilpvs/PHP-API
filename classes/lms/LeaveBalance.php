<?php

require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/DbController.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/Logger.php';

// class for calculating and managing leave balances for employees dynamically based on leave policies and leave applications
class LeaveBalance
{
    private $conn;
    private $logger;

    public function __construct()
    {
        $this->conn = new DBController();
        $config = parse_ini_file($_SERVER['DOCUMENT_ROOT'] . '/app.ini');
        $debugMode = isset($config['generic']['DEBUG_MODE']) && in_array(strtolower($config['generic']['DEBUG_MODE']), ['1', 'true'], true);
        $logDir = $_SERVER['DOCUMENT_ROOT'] . '/logs';
        $this->logger = new Logger($debugMode, $logDir);
    }
    public function getLeaveBalancesForAllEmployees($year = null, $module = 'Leave Management System', $username = 'System')
    {
        $year = $year === null ? (int)date('Y') : (int)$year;
        if ($year < 1) {
            throw new InvalidArgumentException('Year must be a valid positive number');
        }

        $query = 'SELECT
                    u.id AS employee_id,
                    u.email AS employee_email,
                    CONCAT(c.f_name, " ", c.l_name) AS employee_name,
                    lt.id AS leave_type_id,
                    lt.leave_type_name,
                    COALESCE(lp.year, ?) AS year,
                    CASE
                        WHEN REPLACE(REPLACE(REPLACE(UPPER(lt.leave_type_name), " ", ""), "-", ""), "_", "")
                            IN ("CL", "CASUAL", "CASUALLEAVE", "CASUALLEAVECL",
                                "SL", "SICK", "SICKLEAVE", "SICKLEAVESL",
                                "MEDICAL", "MEDICALLEAVE", "MEDICALLEAVESL") THEN 12
                        ELSE lp.annual_quota
                    END AS annual_quota,
                    COALESCE(usage_summary.leaves_taken, 0) AS leaves_taken,
                    GREATEST(
                        CASE
                            WHEN REPLACE(REPLACE(REPLACE(UPPER(lt.leave_type_name), " ", ""), "-", ""), "_", "")
                                IN ("CL", "CASUAL", "CASUALLEAVE", "CASUALLEAVECL",
                                    "SL", "SICK", "SICKLEAVE", "SICKLEAVESL",
                                    "MEDICAL", "MEDICALLEAVE", "MEDICALLEAVESL") THEN 12
                            ELSE lp.annual_quota
                        END - COALESCE(usage_summary.leaves_taken, 0), 0
                    ) AS remaining_leaves
                  FROM tbl_employee e
                  INNER JOIN tbl_users u ON u.id = e.user_id
                  INNER JOIN tbl_contact c ON c.id = e.contact_id
                  CROSS JOIN tbl_leave_types lt
                  LEFT JOIN tbl_leave_policy lp ON lp.leave_type = lt.id AND lp.year = ?
                  LEFT JOIN (
                          SELECT user_id, leave_type,
                              SUM(COALESCE(planned_leave_days, 0)) AS leaves_taken
                    FROM tbl_leave_requests
                    WHERE status = 17
                      AND is_active = 1
                      AND YEAR(start_date) = ?
                    GROUP BY user_id, leave_type
                  ) usage_summary
                    ON usage_summary.user_id = u.id
                   AND usage_summary.leave_type = lt.id
                  WHERE e.emp_status = 1
                    AND (lp.id IS NOT NULL OR REPLACE(REPLACE(REPLACE(UPPER(lt.leave_type_name), " ", ""), "-", ""), "_", "")
                        IN ("CL", "CASUAL", "CASUALLEAVE", "CASUALLEAVECL",
                            "SL", "SICK", "SICKLEAVE", "SICKLEAVESL",
                            "MEDICAL", "MEDICALLEAVE", "MEDICALLEAVESL"))
                  ORDER BY employee_name, lt.leave_type_name';
        $params = [$year, $year, $year];
        $this->logger->logQuery($query, $params, 'classes', $module, $username);

        $balances = $this->conn->runQuery($query, $params);
        require_once __DIR__ . '/LeaveRequests.php';
        $leaveRequests = null;
        foreach ($balances as &$balance) {
            $name = strtoupper(preg_replace('/[^A-Z0-9]/', '', $balance['leave_type_name']));
            if (!in_array($name, [
                'CL', 'CASUAL', 'CASUALLEAVE', 'CASUALLEAVECL',
                'SL', 'SICK', 'SICKLEAVE', 'SICKLEAVESL',
                'MEDICAL', 'MEDICALLEAVE', 'MEDICALLEAVESL'
            ], true)) {
                continue;
            }

            if ($leaveRequests === null) {
                $leaveRequests = new LeaveRequests();
            }
            $query = 'SELECT start_date, end_date FROM tbl_leave_requests
                      WHERE user_id = ? AND leave_type = ? AND status IN (16, 17) AND is_active = 1
                        AND start_date <= ? AND end_date >= ?';
            $yearStart = sprintf('%04d-01-01', $year);
            $yearEnd = sprintf('%04d-12-31', $year);
            $leaveRows = $this->conn->runQuery($query, [
                $balance['employee_id'], $balance['leave_type_id'], $yearEnd, $yearStart
            ]);
            $usedDays = 0;
            foreach ($leaveRows as $leaveRow) {
                $from = max($leaveRow['start_date'], $yearStart);
                $to = min($leaveRow['end_date'], $yearEnd);
                $usedDays += $leaveRequests->calculateWorkingLeaveDays(new DateTime($from), new DateTime($to));
            }
            $balance['annual_quota'] = 12;
            $balance['leaves_taken'] = $usedDays;
            $balance['remaining_leaves'] = max(0, 12 - $usedDays);
        }
        unset($balance);
        return $balances;
    }

    public function getLeaveBalanceForEmployee($employeeId, $year = null, $module = 'Leave Management System', $username = 'System')
    {
        $year = $year === null ? (int)date('Y') : (int)$year;
        if ($year < 1) {
            throw new InvalidArgumentException('Year must be a valid positive number');
        }
        if ((int)$employeeId < 1) {
            throw new InvalidArgumentException('Employee ID must be a valid positive number');
        }

        $balances = $this->getLeaveBalancesForAllEmployees($year, $module, $username);
        return array_values(array_filter(
            $balances,
            static fn($balance) => (int)$balance['employee_id'] === (int)$employeeId
        ));
    }

    public function getLeaveBalanceByEmail($email, $year = null, $module = 'Leave Management System', $username = 'System')
    {
        if (trim((string)$email) === '') {
            throw new InvalidArgumentException('Employee email is required');
        }

        $year = $year === null ? (int)date('Y') : (int)$year;
        $query = 'SELECT id FROM tbl_users WHERE email = ? LIMIT 1';
        $this->logger->logQuery($query, [$email], 'classes', $module, $username);
        $user = $this->conn->runSingle($query, [$email]);

        if (!$user) {
            return [];
        }

        return $this->getLeaveBalanceForEmployee((int)$user['id'], $year, $module, $username);
    }

    // Backward-compatible singular name for callers that calculate one employee's balance.
    public function calculateLeaveBalance($employeeId, $year = null, $module = 'Leave Management System', $username = 'System')
    {
        return $this->getLeaveBalanceForEmployee($employeeId, $year, $module, $username);
    }
}
