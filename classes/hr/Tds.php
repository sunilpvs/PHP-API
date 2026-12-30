<?php

require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/DbController.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/Logger.php';
require_once __DIR__ . '/payslips/PayrollInputGuard.php';

class TdsConflictException extends RuntimeException
{
}

class TdsNotFoundException extends RuntimeException
{
}

class TdsReconciliationRequiredException extends RuntimeException
{
    public $employeeId;
    public $exitPeriod;
    public $fyStartYear;

    public function __construct($employeeId, $exitPeriod, $fyStartYear, $message)
    {
        $this->employeeId = (int)$employeeId;
        $this->exitPeriod = $exitPeriod;
        $this->fyStartYear = (int)$fyStartYear;
        parent::__construct($message);
    }
}

class Tds
{
    private const STATUS_MODULE = 'HRSM';
    private const STATUS_CODES = ['PENDING' => 'P', 'APPROVED' => 'A', 'REJECTED' => 'R', 'SUPERSEDED' => 'S'];
    public const FY_MONTHLY_EXPORT_COLUMNS = [
        4 => 'apr_tds', 5 => 'may_tds', 6 => 'jun_tds',
        7 => 'jul_tds', 8 => 'aug_tds', 9 => 'sep_tds',
        10 => 'oct_tds', 11 => 'nov_tds', 12 => 'dec_tds',
        1 => 'jan_tds', 2 => 'feb_tds', 3 => 'mar_tds',
    ];

    private $conn;
    private $logger;

    public function __construct($connection = null)
    {
        $this->conn = $connection ?: new DBController();
        $config = parse_ini_file($_SERVER['DOCUMENT_ROOT'] . '/app.ini', true);
        $debugMode = isset($config['generic']['DEBUG_MODE']) && in_array(strtolower($config['generic']['DEBUG_MODE']), ['1', 'true'], true);
        $this->logger = new Logger($debugMode, $_SERVER['DOCUMENT_ROOT'] . '/logs');
    }

    private function logQuery($query, array $params, $module, $username)
    {
        $this->logger->logQuery($query, $params, 'classes', $module, $username);
    }

    private function withPayrollLocks(array $employeeIds, callable $operation)
    {
        $employeeIds = array_values(array_unique(array_map('intval', $employeeIds)));
        sort($employeeIds, SORT_NUMERIC);
        $locks = [];
        try {
            foreach ($employeeIds as $employeeId) {
                if ($employeeId > 0) {
                    $locks[$employeeId] = PayrollInputGuard::acquireEmployeeLock($this->conn, $employeeId);
                }
            }
            return $operation(array_fill_keys(array_keys($locks), true));
        } finally {
            foreach (array_reverse($locks) as $lock) {
                PayrollInputGuard::releaseEmployeeLock($this->conn, $lock);
            }
        }
    }

    private function acquireEmployeeOperationLock($employeeId)
    {
        $name = 'hr_tds_employee_' . (int)$employeeId;
        $row = $this->conn->runSingle('SELECT GET_LOCK(?, 10) AS acquired', [$name]);
        if ((int)($row['acquired'] ?? 0) !== 1) {
            throw new TdsConflictException('Employee TDS records are busy; retry the request.');
        }
        return $name;
    }

    private function releaseEmployeeOperationLock($name)
    {
        if ($name !== null) {
            $this->conn->runSingle('SELECT RELEASE_LOCK(?) AS released', [$name]);
        }
    }

    private function acquireEmployeeOperationLocks(array $employeeIds)
    {
        $employeeIds = array_values(array_unique(array_map('intval', $employeeIds)));
        sort($employeeIds);
        $locks = [];
        try {
            foreach ($employeeIds as $employeeId) {
                if ($employeeId > 0) {
                    $locks[] = $this->acquireEmployeeOperationLock($employeeId);
                }
            }
        } catch (Throwable $e) {
            $this->releaseEmployeeOperationLocks($locks);
            throw $e;
        }
        return $locks;
    }

    private function releaseEmployeeOperationLocks(array $locks)
    {
        foreach (array_reverse($locks) as $lock) {
            $this->releaseEmployeeOperationLock($lock);
        }
    }

    private function positiveId($value, $field)
    {
        if (!is_numeric($value) || (int)$value <= 0 || (string)(int)$value !== (string)$value) {
            throw new InvalidArgumentException($field . ' must be a positive integer.');
        }
        return (int)$value;
    }

    private function normalizePeriod($period)
    {
        $period = trim((string)$period);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $period);
        if (!$date || $date->format('Y-m-d') !== $period || $date->format('d') !== '01') {
            throw new InvalidArgumentException('payroll_period must be the first day of a month in YYYY-MM-01 format.');
        }
        return $period;
    }

    private function fyStartYear($period)
    {
        $date = new DateTimeImmutable($period);
        $year = (int)$date->format('Y');
        return (int)$date->format('n') >= 4 ? $year : $year - 1;
    }

    private function normalizeAmount($amount)
    {
        if (!is_scalar($amount) || !preg_match('/^(?:0|[1-9]\d{0,9})(?:\.\d{1,2})?$/D', trim((string)$amount))) {
            throw new InvalidArgumentException('TDS amount must be a non-negative amount with at most two decimal places.');
        }
        $parts = explode('.', trim((string)$amount), 2);
        return $parts[0] . '.' . str_pad($parts[1] ?? '', 2, '0');
    }

    private function amountToMinorUnits($amount)
    {
        $amount = $this->normalizeAmount($amount);
        [$whole, $fraction] = explode('.', $amount, 2);
        return ((int)$whole * 100) + (int)$fraction;
    }

    private function minorUnitsToAmount($minorUnits)
    {
        $negative = $minorUnits < 0;
        $minorUnits = abs((int)$minorUnits);
        return ($negative ? '-' : '') . intdiv($minorUnits, 100) . '.' . str_pad((string)($minorUnits % 100), 2, '0', STR_PAD_LEFT);
    }

    private function statusId($statusCode)
    {
        $statusCode = strtoupper(trim((string)$statusCode));
        if (!isset(self::STATUS_CODES[$statusCode])) {
            throw new InvalidArgumentException('Unknown TDS reconciliation status.');
        }
        $code = self::STATUS_CODES[$statusCode];
        $row = $this->conn->runSingle(
            'SELECT id FROM tbl_status WHERE UPPER(TRIM(code)) = ? AND UPPER(TRIM(module)) = ?',
            [$code, self::STATUS_MODULE]
        );
        if (!$row) {
            throw new RuntimeException('Required HRSM status is missing: ' . $code);
        }
        return (int)$row['id'];
    }

    private function getMonthForUpdate($period, $userId)
    {
        $period = $this->normalizePeriod($period);
        $this->conn->runQuery(
            "INSERT IGNORE INTO hr_tds_month (payroll_period, fy_start_year, status, created_by)
             VALUES (?, ?, 'OPEN', ?)",
            [$period, $this->fyStartYear($period), (int)$userId]
        );
        $month = $this->conn->runSingle(
            'SELECT id, payroll_period, fy_start_year, status FROM hr_tds_month WHERE payroll_period = ? FOR UPDATE',
            [$period]
        );
        if (!$month) {
            throw new RuntimeException('Unable to create or load the TDS payroll month.');
        }
        return $month;
    }

    private function employeeMonthRows($period, array $filters = [])
    {
        $where = ['m.payroll_period = ?'];
        $params = [$period];
        if (isset($filters['entity_id']) && $filters['entity_id'] !== '') {
            $where[] = 'e.entity_id = ?';
            $params[] = $this->positiveId($filters['entity_id'], 'entity_id');
        }
        if (isset($filters['search']) && trim((string)$filters['search']) !== '') {
            $where[] = '(e.emp_code LIKE ? OR CONCAT(c.f_name, " ", c.l_name) LIKE ?)';
            $search = '%' . trim((string)$filters['search']) . '%';
            $params[] = $search;
            $params[] = $search;
        }
        if (isset($filters['status'])) {
            $status = strtoupper(trim((string)$filters['status']));
            if (in_array($status, ['OPEN', 'LOCKED'], true)) {
                $where[] = 'i.status = ?';
                $params[] = $status;
            } elseif (in_array($status, ['MISSING', 'ENTERED'], true)) {
                $where[] = $status === 'MISSING'
                    ? 'i.tds_amount IS NULL'
                    : 'i.tds_amount IS NOT NULL';
            }
        }
        $query = "SELECT i.id AS item_id, i.tds_month_id, i.employee_id, i.tds_amount,
                         i.status AS item_lock_status,
                         NULLIF(CONCAT_WS(' ', item_lock_contact.f_name, item_lock_contact.l_name), '') AS item_locked_by,
                         i.locked_by AS item_locked_by_id, i.locked_at AS item_locked_at,
                         i.status AS effective_lock_status,
                         CASE WHEN p.status = 'LOCKED' THEN 1 ELSE 0 END AS payslip_locked,
                         i.source,
                         m.payroll_period, m.fy_start_year, m.status AS month_status,
                         NULLIF(CONCAT_WS(' ', month_lock_contact.f_name, month_lock_contact.l_name), '') AS locked_by,
                         m.locked_by AS locked_by_id, m.locked_at, e.emp_code, e.old_emp_code, e.entity_id,
                         ent.entity_name, CONCAT(c.f_name, ' ', c.l_name) AS employee_name,
                         CASE WHEN i.tds_amount IS NULL THEN 'MISSING' ELSE 'ENTERED' END AS item_status
                  FROM hr_tds_month_item i
                  JOIN hr_tds_month m ON m.id = i.tds_month_id
                  JOIN tbl_employee e ON e.id = i.employee_id
                  JOIN tbl_contact c ON c.id = e.contact_id
                  JOIN tbl_entity ent ON ent.id = e.entity_id
                  LEFT JOIN tbl_users item_lock_user ON item_lock_user.id = i.locked_by
                  LEFT JOIN tbl_contact item_lock_contact ON item_lock_contact.id = item_lock_user.contact_id
                  LEFT JOIN tbl_users month_lock_user ON month_lock_user.id = m.locked_by
                  LEFT JOIN tbl_contact month_lock_contact ON month_lock_contact.id = month_lock_user.contact_id
                  LEFT JOIN hr_payslip p ON p.employee_id = i.employee_id AND p.payroll_period = m.payroll_period
                  WHERE " . implode(' AND ', $where) . "
                  ORDER BY ent.entity_name, e.emp_code";
        $this->logQuery($query, $params, 'Human Resource Management', 'TDS');
        $rows = $this->conn->runQuery($query, $params);
        foreach ($rows as &$row) {
            $row['payslip_locked'] = (bool)$row['payslip_locked'];
        }
        unset($row);
        return $rows;
    }

    public function getMonth($period, array $filters = [])
    {
        $period = $this->normalizePeriod($period);
        $month = $this->conn->runSingle(
            "SELECT m.id, m.payroll_period, m.fy_start_year, m.status,
                    NULLIF(CONCAT_WS(' ', lock_contact.f_name, lock_contact.l_name), '') AS locked_by,
                    m.locked_by AS locked_by_id, m.locked_at, m.created_by, m.created_at
             FROM hr_tds_month m
             LEFT JOIN tbl_users lock_user ON lock_user.id = m.locked_by
             LEFT JOIN tbl_contact lock_contact ON lock_contact.id = lock_user.contact_id
             WHERE m.payroll_period = ?",
            [$period]
        );
        if (!$month) {
            return null;
        }
        $month['items'] = $this->employeeMonthRows($period, $filters);
        return $month;
    }

    public function getEmployeeMonthHistory($period, $employeeId)
    {
        $period = $this->normalizePeriod($period);
        $employeeId = $this->positiveId($employeeId, 'employee_id');
        $item = $this->conn->runSingle(
            "SELECT i.id AS item_id, i.employee_id, e.emp_code,
                    NULLIF(CONCAT_WS(' ', c.f_name, c.l_name), '') AS employee_name,
                    m.payroll_period
             FROM hr_tds_month_item i
             JOIN hr_tds_month m ON m.id = i.tds_month_id
             JOIN tbl_employee e ON e.id = i.employee_id
             LEFT JOIN tbl_contact c ON c.id = e.contact_id
             WHERE m.payroll_period = ? AND i.employee_id = ?",
            [$period, $employeeId]
        );
        if (!$item) {
            throw new TdsNotFoundException('Employee is not in this TDS month roster.');
        }

        $query = "SELECT audit_history.audit_id, audit_history.event_type, audit_history.action,
                         audit_history.old_amount, audit_history.new_amount,
                         audit_history.old_status, audit_history.new_status,
                         audit_history.source, audit_history.reason,
                         audit_history.actor_id, audit_history.actor_name, audit_history.occurred_at
                  FROM (
                      SELECT a.id AS audit_id, 'AMOUNT_CHANGE' AS event_type, 'AMOUNT_CHANGED' AS action,
                             a.old_amount, a.new_amount, NULL AS old_status, NULL AS new_status,
                             a.change_source AS source, a.change_reason AS reason,
                             a.changed_by AS actor_id,
                             NULLIF(CONCAT_WS(' ', c.f_name, c.l_name), '') AS actor_name,
                             a.changed_at AS occurred_at
                      FROM hr_tds_month_item_audit a
                      LEFT JOIN tbl_users u ON u.id = a.changed_by
                      LEFT JOIN tbl_contact c ON c.id = u.contact_id
                      WHERE a.month_item_id = ?
                      UNION ALL
                      SELECT i.id AS audit_id, 'RECORD_CREATED' AS event_type, 'ROSTERED' AS action,
                             NULL AS old_amount, NULL AS new_amount,
                             NULL AS old_status, NULL AS new_status,
                             NULL AS source, NULL AS reason,
                             i.created_by AS actor_id,
                             NULLIF(CONCAT_WS(' ', c.f_name, c.l_name), '') AS actor_name,
                             i.created_at AS occurred_at
                      FROM hr_tds_month_item i
                      LEFT JOIN tbl_users u ON u.id = i.created_by
                      LEFT JOIN tbl_contact c ON c.id = u.contact_id
                      WHERE i.id = ?
                      UNION ALL
                      SELECT a.id AS audit_id, 'LOCK_CHANGE' AS event_type, a.action,
                             NULL AS old_amount, NULL AS new_amount, a.old_status, a.new_status,
                             NULL AS source, a.reason,
                             a.acted_by AS actor_id,
                             NULLIF(CONCAT_WS(' ', c.f_name, c.l_name), '') AS actor_name,
                             a.acted_at AS occurred_at
                      FROM hr_tds_month_item_lock_audit a
                      LEFT JOIN tbl_users u ON u.id = a.acted_by
                      LEFT JOIN tbl_contact c ON c.id = u.contact_id
                      WHERE a.month_item_id = ?
                  ) AS audit_history
                  ORDER BY audit_history.occurred_at DESC, audit_history.audit_id DESC,
                           audit_history.event_type ASC";
        $params = [(int)$item['item_id'], (int)$item['item_id'], (int)$item['item_id']];
        $this->logQuery($query, $params, 'Human Resource Management', 'TDS');
        return [
            'payroll_period' => $item['payroll_period'],
            'employee_id' => (int)$item['employee_id'],
            'employee_code' => $item['emp_code'],
            'employee_name' => $item['employee_name'],
            'item_id' => (int)$item['item_id'],
            'history' => $this->conn->runQuery($query, $params),
        ];
    }

    public function listMonths(array $filters = [])
    {
        $where = [];
        $params = [];
        if (!empty($filters['fy_start_year'])) {
            $fy = (int)$filters['fy_start_year'];
            if ($fy < 2000 || $fy > 2100) {
                throw new InvalidArgumentException('fy_start_year is invalid.');
            }
            $where[] = 'm.fy_start_year = ?';
            $params[] = $fy;
        }
        if (!empty($filters['payroll_period'])) {
            $where[] = 'm.payroll_period = ?';
            $params[] = $this->normalizePeriod($filters['payroll_period']);
        }
        if (isset($filters['month_status']) && in_array(strtoupper((string)$filters['month_status']), ['OPEN', 'LOCKED'], true)) {
            $where[] = 'm.status = ?';
            $params[] = strtoupper((string)$filters['month_status']);
        }
        $query = "SELECT m.id, m.payroll_period, m.fy_start_year, m.status, m.locked_by, m.locked_at,
                         COUNT(i.id) AS employee_count,
                         SUM(i.tds_amount IS NULL) AS missing_count,
                         COALESCE(SUM(i.tds_amount), 0.00) AS entered_total
                  FROM hr_tds_month m
                  LEFT JOIN hr_tds_month_item i ON i.tds_month_id = m.id"
            . (empty($where) ? '' : ' WHERE ' . implode(' AND ', $where))
            . ' GROUP BY m.id ORDER BY m.payroll_period DESC';
        return $this->conn->runQuery($query, $params);
    }

    public function listMonthlyItems(array $filters = [])
    {
        $where = [];
        $params = [];
        if (!empty($filters['fy_start_year'])) {
            $where[] = 'm.fy_start_year = ?';
            $params[] = (int)$filters['fy_start_year'];
        }
        if (!empty($filters['payroll_period'])) {
            $where[] = 'm.payroll_period = ?';
            $params[] = $this->normalizePeriod($filters['payroll_period']);
        }
        // if no entity_id filter is provided, all entities will be included (no filter applied)
        if (!empty($filters['entity_id'])) {
            $where[] = 'e.entity_id = ?';
            $params[] = $this->positiveId($filters['entity_id'], 'entity_id');
        } else {
            // no entity_id is provided so include all entities
            $where[] = 'e.entity_id IS NOT NULL'; // include all entities when no filter is applied
        }
        if (isset($filters['search']) && trim((string)$filters['search']) !== '') {
            $where[] = '(e.emp_code LIKE ? OR CONCAT(c.f_name, " ", c.l_name) LIKE ?)';
            $search = '%' . trim((string)$filters['search']) . '%';
            $params[] = $search;
            $params[] = $search;
        }
        // get the status filter value if provided. 
        // If not provided, default to including all statuses (no filter applied)
        if (isset($filters['status'])) {
            $status = strtoupper(trim((string)$filters['status']));
            if (in_array($status, ['OPEN', 'LOCKED'], true)) {
                $where[] = 'i.status = ?';
                $params[] = $status;
            } elseif (in_array($status, ['MISSING', 'ENTERED'], true)) {
                $where[] = $status === 'MISSING' ? 'i.tds_amount IS NULL' : 'i.tds_amount IS NOT NULL';
            } else {
                // throw new InvalidArgumentException('status must be OPEN, LOCKED, MISSING, or ENTERED.');
                $where[] = 'm.status IS NOT NULL';
            }
        }
        $query = "SELECT i.id AS item_id, i.employee_id, e.emp_code, e.old_emp_code, e.entity_id,
                         ent.entity_name, CONCAT(c.f_name, ' ', c.l_name) AS employee_name,
                         m.payroll_period, m.fy_start_year, m.status AS month_status,
                         i.tds_amount, i.status AS item_lock_status,
                         CASE WHEN p.status = 'LOCKED' THEN 1 ELSE 0 END AS payslip_locked,
                         i.locked_by AS item_locked_by, 
                         i.locked_at AS item_locked_at,
                         i.status AS effective_lock_status,
                         i.source, m.locked_by, m.locked_at,
                         CASE WHEN i.tds_amount IS NULL THEN 'MISSING' ELSE 'ENTERED' END AS item_status
                  FROM hr_tds_month_item i
                  JOIN hr_tds_month m ON m.id = i.tds_month_id
                  JOIN tbl_employee e ON e.id = i.employee_id
                  JOIN tbl_contact c ON c.id = e.contact_id
                  JOIN tbl_entity ent ON ent.id = e.entity_id
                  LEFT JOIN hr_payslip p ON p.employee_id = i.employee_id AND p.payroll_period = m.payroll_period"
            . (empty($where) ? '' : ' WHERE ' . implode(' AND ', $where))
            . ' ORDER BY m.payroll_period DESC, ent.entity_name, e.emp_code';
        $rows = $this->conn->runQuery($query, $params);
        foreach ($rows as &$row) {
            $row['payslip_locked'] = (bool)$row['payslip_locked'];
        }
        unset($row);
        return $rows;
    }

    public function createOrRefreshMonth($period, $userId, array &$skipped = [])
    {
        $period = $this->normalizePeriod($period);
        $userId = $this->positiveId($userId, 'user_id');
        $candidates = $this->conn->runQuery(
            'SELECT e.id AS employee_id FROM tbl_employee e
             WHERE e.emp_status = 1 AND e.tds_applicable = 1
               AND NOT EXISTS (
                   SELECT 1 FROM hr_tds_month_item i
                   JOIN hr_tds_month m ON m.id = i.tds_month_id
                   WHERE m.payroll_period = ? AND i.employee_id = e.id
               )
             ORDER BY e.id',
            [$period]
        );
        $employeeIds = array_column($candidates, 'employee_id');
        return $this->withPayrollLocks($employeeIds, function ($guarded) use ($period, $userId, &$skipped) {
            $eligible = [];
            foreach (array_keys($guarded) as $employeeId) {
                if (PayrollInputGuard::isMonthLocked($this->conn, $employeeId, $period)) {
                    $skipped[] = [
                        'employee_id' => $employeeId,
                        'reason' => 'Unlock the employee payslip for ' . $period . ' before changing TDS.',
                    ];
                } else {
                    $eligible[] = $employeeId;
                }
            }
            return $this->createOrRefreshMonthGuarded($period, $userId, $eligible);
        });
    }

    private function createOrRefreshMonthGuarded($period, $userId, array $eligible)
    {
        $this->conn->beginTrans();
        try {
            $month = $this->getMonthForUpdate($period, $userId);
            if ($eligible) {
                $query = "INSERT IGNORE INTO hr_tds_month_item (tds_month_id, employee_id, tds_amount, source, created_by)
                          SELECT ?, e.id, NULL, 'MANUAL', ?
                          FROM tbl_employee e
                          WHERE e.emp_status = 1 AND e.tds_applicable = 1
                            AND e.id IN (" . implode(',', array_fill(0, count($eligible), '?')) . ')';
                $params = array_merge([(int)$month['id'], $userId], $eligible);
                $this->logQuery($query, $params, 'Human Resource Management', $userId);
                $this->conn->runQuery($query, $params);
            }
            $this->conn->commitTrans();
        } catch (Throwable $e) {
            $this->conn->rollbackTrans();
            throw $e;
        }
        return $this->getMonth($period);
    }

    public function updateMonthItem($period, $employeeId, $amount, $reason, $userId)
    {
        $period = $this->normalizePeriod($period);
        $employeeId = $this->positiveId($employeeId, 'employee_id');
        $userId = $this->positiveId($userId, 'user_id');
        $amount = $this->normalizeAmount($amount);
        $reason = trim((string)$reason);

        return $this->withPayrollLocks([$employeeId], function () use ($period, $employeeId, $amount, $reason, $userId) {
            PayrollInputGuard::assertMonthOpen($this->conn, $employeeId, $period, 'TDS');
            return $this->updateMonthItemUnlocked($period, $employeeId, $amount, $reason, $userId);
        });
    }

    private function updateMonthItemUnlocked($period, $employeeId, $amount, $reason, $userId)
    {
        $operationLock = $this->acquireEmployeeOperationLock($employeeId);
        $this->conn->beginTrans();
        try {
            $month = $this->conn->runSingle(
                'SELECT id, status FROM hr_tds_month WHERE payroll_period = ? FOR UPDATE',
                [$period]
            );
            if (!$month) {
                throw new TdsNotFoundException('TDS month not found. Refresh the month roster first.');
            }
            $item = $this->conn->runSingle(
                'SELECT id, tds_amount, status FROM hr_tds_month_item WHERE tds_month_id = ? AND employee_id = ? FOR UPDATE',
                [(int)$month['id'], $employeeId]
            );
            if (!$item) {
                throw new TdsNotFoundException('Employee is not in this TDS month roster. Refresh the roster first.');
            }
            if ($item['status'] === 'LOCKED') {
                throw new TdsConflictException('An individually locked TDS record cannot be edited. Unlock it first.');
            }
            if ($item['tds_amount'] !== null && $this->normalizeAmount($item['tds_amount']) !== $amount && $reason === '') {
                throw new InvalidArgumentException('A reason is required when changing an entered TDS amount.');
            }
            $this->conn->runQuery(
                'UPDATE hr_tds_month_item SET tds_amount = ?, source = \'MANUAL\', updated_by = ? WHERE id = ?',
                [$amount, $userId, (int)$item['id']]
            );
            $this->conn->runQuery(
                'INSERT INTO hr_tds_month_item_audit (month_item_id, old_amount, new_amount, change_source, change_reason, changed_by)
                 VALUES (?, ?, ?, \'MANUAL\', ?, ?)',
                [(int)$item['id'], $item['tds_amount'], $amount, $reason !== '' ? $reason : null, $userId]
            );
            $this->conn->commitTrans();
        } catch (Throwable $e) {
            $this->conn->rollbackTrans();
            throw $e;
        } finally {
            $this->releaseEmployeeOperationLock($operationLock);
        }
        return $this->getMonth($period);
    }

    public function setMonthItemLocks($period, array $employeeIds, $lock, $reason, $userId, $allRows = false)
    {
        $period = $this->normalizePeriod($period);
        $userId = $this->positiveId($userId, 'user_id');
        if (!is_bool($lock)) {
            throw new InvalidArgumentException('lock must be a boolean value.');
        }
        $reason = trim((string)$reason);
        if (strlen($reason) > 1000) {
            throw new InvalidArgumentException('reason must not exceed 1000 characters.');
        }
        if (!$lock && $reason === '') {
            throw new InvalidArgumentException('A reason is required to unlock TDS employee records.');
        }
        if (!$allRows && empty($employeeIds)) {
            throw new InvalidArgumentException('employee_ids must contain at least one employee.');
        }
        if (!$allRows && count($employeeIds) > 500) {
            throw new InvalidArgumentException('No more than 500 employee records can be processed at once.');
        }
        if (!$allRows) {
            $employeeIds = array_values(array_unique(array_map(function ($employeeId) {
                return $this->positiveId($employeeId, 'employee_id');
            }, $employeeIds)));
        }

        $guardIds = $employeeIds;
        if ($allRows) {
            $rows = $this->conn->runQuery(
                'SELECT i.employee_id FROM hr_tds_month_item i
                 JOIN hr_tds_month m ON m.id = i.tds_month_id
                 WHERE m.payroll_period = ? ORDER BY i.employee_id',
                [$period]
            );
            $guardIds = array_column($rows, 'employee_id');
        }
        return $this->withPayrollLocks($guardIds, function ($guarded) use ($period, $employeeIds, $lock, $reason, $userId, $allRows) {
            return $this->setMonthItemLocksGuarded($period, $employeeIds, $lock, $reason, $userId, $allRows, $guarded);
        });
    }

    private function setMonthItemLocksGuarded($period, array $employeeIds, $lock, $reason, $userId, $allRows, array $guarded)
    {
        $operationLocks = $allRows ? [] : $this->acquireEmployeeOperationLocks($employeeIds);
        $this->conn->beginTrans();
        try {
            $month = $this->conn->runSingle(
                'SELECT id, fy_start_year, status FROM hr_tds_month WHERE payroll_period = ? FOR UPDATE',
                [$period]
            );
            if (!$month) {
                throw new TdsNotFoundException('TDS month not found. Create or refresh the month first.');
            }
            if ($allRows && $month['status'] !== 'OPEN') {
                $this->conn->runQuery(
                    "UPDATE hr_tds_month
                     SET status = 'OPEN', locked_by = NULL, locked_at = NULL, updated_by = ?
                     WHERE id = ?",
                    [$userId, (int)$month['id']]
                );
            }

            if ($allRows) {
                $selectQuery = 'SELECT id, employee_id, tds_amount, status
                                FROM hr_tds_month_item
                                WHERE tds_month_id = ? ORDER BY employee_id
                                FOR UPDATE';
                $selectParams = [(int)$month['id']];
            } else {
                $placeholders = implode(',', array_fill(0, count($employeeIds), '?'));
                $selectQuery = 'SELECT id, employee_id, tds_amount, status
                                FROM hr_tds_month_item
                                WHERE tds_month_id = ? AND employee_id IN (' . $placeholders . ')
                                FOR UPDATE';
                $selectParams = array_merge([(int)$month['id']], $employeeIds);
            }
            $this->logQuery($selectQuery, $selectParams, 'Human Resource Management', $userId);
            $items = $this->conn->runQuery($selectQuery, $selectParams);
            $itemsByEmployeeId = [];
            foreach ($items as $item) {
                $itemsByEmployeeId[(int)$item['employee_id']] = $item;
            }
            if ($allRows) {
                $employeeIds = array_map('intval', array_keys($itemsByEmployeeId));
            }

            $statusIds = null;
            $results = [];
            foreach ($employeeIds as $employeeId) {
                if (!isset($itemsByEmployeeId[$employeeId])) {
                    $results[] = [
                        'employee_id' => $employeeId,
                        'status' => 'skipped',
                        'reason' => 'Employee is not in this TDS month roster. Refresh the roster first.',
                    ];
                    continue;
                }

                $item = $itemsByEmployeeId[$employeeId];
                if (!isset($guarded[$employeeId])) {
                    $results[] = [
                        'employee_id' => $employeeId,
                        'status' => 'skipped',
                        'reason' => 'TDS roster changed during the operation. Refresh and retry.',
                    ];
                    continue;
                }
                if (PayrollInputGuard::isMonthLocked($this->conn, $employeeId, $period)) {
                    $results[] = [
                        'employee_id' => $employeeId,
                        'status' => 'skipped',
                        'reason' => 'Unlock the employee payslip for ' . $period . ' before changing TDS.',
                    ];
                    continue;
                }
                if ($lock && $item['status'] === 'LOCKED') {
                    $results[] = [
                        'employee_id' => $employeeId,
                        'status' => 'skipped',
                        'reason' => 'TDS employee record is already locked.',
                    ];
                    continue;
                }
                if (!$lock && $item['status'] !== 'LOCKED') {
                    $results[] = [
                        'employee_id' => $employeeId,
                        'status' => 'skipped',
                        'reason' => 'TDS employee record is not individually locked.',
                    ];
                    continue;
                }
                if ($lock && $item['tds_amount'] === null) {
                    $results[] = [
                        'employee_id' => $employeeId,
                        'status' => 'skipped',
                        'reason' => 'Enter a TDS amount before locking this employee record.',
                    ];
                    continue;
                }

                if ($statusIds === null) {
                    $statusIds = [
                        'PENDING' => $this->statusId('PENDING'),
                        'APPROVED' => $this->statusId('APPROVED'),
                    ];
                }
                $newStatus = $lock ? 'LOCKED' : 'OPEN';
                $updateQuery = $lock
                    ? "UPDATE hr_tds_month_item
                       SET status = 'LOCKED', locked_by = ?, locked_at = NOW(), updated_by = ?
                       WHERE id = ? AND status = 'OPEN'"
                    : "UPDATE hr_tds_month_item
                       SET status = 'OPEN', locked_by = NULL, locked_at = NULL, updated_by = ?
                       WHERE id = ? AND status = 'LOCKED'";
                $updateParams = $lock
                    ? [$userId, $userId, (int)$item['id']]
                    : [$userId, (int)$item['id']];
                $this->logQuery($updateQuery, $updateParams, 'Human Resource Management', $userId);
                $this->conn->runQuery($updateQuery, $updateParams);
                $this->conn->runQuery(
                    'INSERT INTO hr_tds_month_item_lock_audit
                        (month_item_id, action, old_status, new_status, reason, acted_by)
                     VALUES (?, ?, ?, ?, ?, ?)',
                    [
                        (int)$item['id'],
                        $lock ? 'LOCK' : 'UNLOCK',
                        $lock ? 'OPEN' : 'LOCKED',
                        $newStatus,
                        $reason !== '' ? $reason : null,
                        $userId,
                    ]
                );
                $reconciliation = $this->conn->runSingle(
                    'SELECT id FROM hr_tds_reconciliation_request
                     WHERE employee_id = ? AND fy_start_year = ? AND through_period >= ?
                       AND status IN (?, ?) LIMIT 1',
                    [
                        $employeeId,
                        (int)$month['fy_start_year'],
                        $period,
                        $statusIds['PENDING'],
                        $statusIds['APPROVED'],
                    ]
                );
                if ($reconciliation) {
                    $this->conn->runQuery(
                        'UPDATE hr_tds_reconciliation_request
                         SET status = ?
                         WHERE employee_id = ? AND fy_start_year = ? AND through_period >= ?
                           AND status IN (?, ?)',
                        [
                            $this->statusId('SUPERSEDED'),
                            $employeeId,
                            (int)$month['fy_start_year'],
                            $period,
                            $statusIds['PENDING'],
                            $statusIds['APPROVED'],
                        ]
                    );
                }
                $results[] = [
                    'employee_id' => $employeeId,
                    'status' => $lock ? 'locked' : 'unlocked',
                ];
            }
            if ($allRows && $lock) {
                $missingEmployees = $this->conn->runQuery(
                    'SELECT e.id AS employee_id, p.id AS locked_payslip_id
                     FROM tbl_employee e
                     LEFT JOIN hr_payslip p ON p.employee_id = e.id
                         AND p.payroll_period = ? AND p.status = \'LOCKED\'
                     WHERE e.emp_status = 1 AND e.tds_applicable = 1
                       AND NOT EXISTS (
                           SELECT 1 FROM hr_tds_month_item i
                           WHERE i.tds_month_id = ? AND i.employee_id = e.id
                       )
                     ORDER BY e.id',
                    [$period, (int)$month['id']]
                );
                foreach ($missingEmployees as $missingEmployee) {
                    $results[] = [
                        'employee_id' => (int)$missingEmployee['employee_id'],
                        'status' => 'skipped',
                        'reason' => $missingEmployee['locked_payslip_id'] !== null
                            ? 'Unlock the employee payslip for ' . $period . ' before changing TDS.'
                            : 'Employee is not in this TDS month roster. Refresh the roster first.',
                    ];
                }
            }
            $this->conn->commitTrans();
        } catch (Throwable $e) {
            $this->conn->rollbackTrans();
            throw $e;
        } finally {
            $this->releaseEmployeeOperationLocks($operationLocks);
        }
        return $results;
    }

    public function setAllMonthItemLocks($period, $lock, $reason, $userId)
    {
        return $this->setMonthItemLocks($period, [], $lock, $reason, $userId, true);
    }

    public function lockMonth($period, $userId, $confirmEmpty = false)
    {
        $this->setAllMonthItemLocks($period, true, '', $userId);
        return $this->getMonth($period);
    }

    public function unlockMonth($period, $reason, $userId)
    {
        $this->setAllMonthItemLocks($period, false, $reason, $userId);
        return $this->getMonth($period);
    }

    public function getEmployeeSummary($employeeId, $fyStartYear)
    {
        $employeeId = $this->positiveId($employeeId, 'employee_id');
        $fyStartYear = (int)$fyStartYear;
        if ($fyStartYear < 2000 || $fyStartYear > 2100) {
            throw new InvalidArgumentException('fy_start_year is invalid.');
        }
        $start = sprintf('%04d-04-01', $fyStartYear);
        $end = sprintf('%04d-03-01', $fyStartYear + 1);
        $months = $this->conn->runQuery(
            "SELECT m.payroll_period, m.status AS month_status, m.locked_at,
                    NULLIF(CONCAT_WS(' ', month_lock_contact.f_name, month_lock_contact.l_name), '') AS locked_by,
                    m.locked_by AS locked_by_id,
                    i.tds_amount, i.source, i.status AS item_lock_status,
                    i.locked_at AS item_locked_at,
                    NULLIF(CONCAT_WS(' ', item_lock_contact.f_name, item_lock_contact.l_name), '') AS item_locked_by,
                    i.locked_by AS item_locked_by_id,
                    i.status AS effective_lock_status,
                    CASE WHEN p.status = 'LOCKED' THEN 1 ELSE 0 END AS payslip_locked
             FROM hr_tds_month m
             LEFT JOIN hr_tds_month_item i ON i.tds_month_id = m.id AND i.employee_id = ?
             LEFT JOIN tbl_users month_lock_user ON month_lock_user.id = m.locked_by
             LEFT JOIN tbl_contact month_lock_contact ON month_lock_contact.id = month_lock_user.contact_id
             LEFT JOIN tbl_users item_lock_user ON item_lock_user.id = i.locked_by
             LEFT JOIN tbl_contact item_lock_contact ON item_lock_contact.id = item_lock_user.contact_id
             LEFT JOIN hr_payslip p ON p.employee_id = ? AND p.payroll_period = m.payroll_period
             WHERE m.payroll_period >= ? AND m.payroll_period <= ?
             ORDER BY m.payroll_period",
            [$employeeId, $employeeId, $start, $end]
        );
        foreach ($months as &$month) {
            $month['payslip_locked'] = (bool)$month['payslip_locked'];
        }
        unset($month);
        $reconciliation = $this->conn->runQuery(
            'SELECT r.*, s.code AS status_code, s.status AS status_name
             FROM hr_tds_reconciliation_request r
             JOIN tbl_status s ON s.id = r.status
             WHERE r.employee_id = ? AND r.fy_start_year = ?
             ORDER BY r.version_no DESC',
            [$employeeId, $fyStartYear]
        );
        $lockedTotalMinor = 0;
        $positiveMonths = 0;
        $zeroMonths = 0;
        foreach ($months as $month) {
            if (($month['item_lock_status'] ?? 'OPEN') === 'LOCKED' && $month['tds_amount'] !== null) {
                $lockedTotalMinor += $this->amountToMinorUnits($month['tds_amount']);
                if ($this->amountToMinorUnits($month['tds_amount']) > 0) {
                    $positiveMonths++;
                } else {
                    $zeroMonths++;
                }
            }
        }
        $approved = null;
        foreach ($reconciliation as $request) {
            if ($request['status_code'] === 'A') {
                $approved = $request;
                break;
            }
        }
        return [
            'fy_start_year' => $fyStartYear,
            'locked_monthly_total' => $this->minorUnitsToAmount($lockedTotalMinor),
            'finance_confirmed_total' => $approved['finance_confirmed_total'] ?? null,
            'variance_amount' => $approved['variance_amount'] ?? null,
            'positive_deduction_month_count' => $positiveMonths,
            'zero_deduction_month_count' => $zeroMonths,
            'months' => $months,
            'reconciliation_requests' => $reconciliation,
        ];
    }

    public function getFySummaryRows($fyStartYear, array $filters = [])
    {
        $fyStartYear = (int)$fyStartYear;
        if ($fyStartYear < 2000 || $fyStartYear > 2100) {
            throw new InvalidArgumentException('fy_start_year is invalid.');
        }
        $start = sprintf('%04d-04-01', $fyStartYear);
        $end = sprintf('%04d-03-01', $fyStartYear + 1);
        $where = ['(e.tds_applicable = 1 OR EXISTS (
                        SELECT 1 FROM hr_tds_month_item i
                        JOIN hr_tds_month m ON m.id = i.tds_month_id
                        WHERE i.employee_id = e.id AND m.payroll_period BETWEEN ? AND ?
                    ) OR EXISTS (
                        SELECT 1 FROM hr_tds_reconciliation_request r
                        WHERE r.employee_id = e.id AND r.fy_start_year = ?
                    ))'];
        $params = [$start, $end, $fyStartYear];
        if (!empty($filters['entity_id'])) {
            $where[] = 'e.entity_id = ?';
            $params[] = $this->positiveId($filters['entity_id'], 'entity_id');
        }
        if (isset($filters['search']) && trim((string)$filters['search']) !== '') {
            $where[] = '(e.emp_code LIKE ? OR CONCAT(c.f_name, " ", c.l_name) LIKE ?)';
            $search = '%' . trim((string)$filters['search']) . '%';
            $params[] = $search;
            $params[] = $search;
        }
        $employees = $this->conn->runQuery(
            'SELECT e.id AS employee_id, e.emp_code, e.entity_id, ent.entity_name,
                    CONCAT(c.f_name, " ", c.l_name) AS employee_name
             FROM tbl_employee e
             JOIN tbl_contact c ON c.id = e.contact_id
             JOIN tbl_entity ent ON ent.id = e.entity_id
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY ent.entity_name, e.emp_code',
            $params
        );
        $rows = [];
        foreach ($employees as $employee) {
            $summary = $this->getEmployeeSummary((int)$employee['employee_id'], $fyStartYear);
            $row = [
                'employee_id' => (int)$employee['employee_id'],
                'emp_code' => $employee['emp_code'],
                'employee_name' => $employee['employee_name'],
                'entity_name' => $employee['entity_name'],
                'fy_start_year' => $fyStartYear,
                'locked_monthly_total' => $summary['locked_monthly_total'],
                'finance_confirmed_total' => $summary['finance_confirmed_total'],
                'variance_amount' => $summary['variance_amount'],
                'positive_deduction_month_count' => $summary['positive_deduction_month_count'],
                'zero_deduction_month_count' => $summary['zero_deduction_month_count'],
                'reconciliation_status' => $summary['reconciliation_requests'][0]['status_name'] ?? null,
            ];
            foreach (self::FY_MONTHLY_EXPORT_COLUMNS as $column) {
                $row[$column] = null;
            }
            foreach ($summary['months'] as $month) {
                if (($month['item_lock_status'] ?? 'OPEN') === 'LOCKED' && $month['tds_amount'] !== null) {
                    $monthNumber = (int)substr($month['payroll_period'], 5, 2);
                    $row[self::FY_MONTHLY_EXPORT_COLUMNS[$monthNumber]] = $month['tds_amount'];
                }
            }
            $rows[] = $row;
        }
        return $rows;
    }

    private function applicablePeriods($employeeId, $fyStartYear, $throughPeriod)
    {
        $fyStart = sprintf('%04d-04-01', $fyStartYear);
        $events = $this->conn->runQuery(
            'SELECT old_value, new_value, effective_period
             FROM hr_tds_applicability_audit
             WHERE employee_id = ? AND effective_period <= ?
             ORDER BY effective_period, id',
            [$employeeId, $throughPeriod]
        );
        $state = false;
        foreach ($events as $event) {
            if ($event['effective_period'] < $fyStart) {
                $state = (bool)$event['new_value'];
            }
        }
        $months = [];
        $period = $fyStart;
        while ($period <= $throughPeriod) {
            $wasApplicable = $state;
            foreach ($events as $event) {
                if ($event['effective_period'] === $period) {
                    $state = (bool)$event['new_value'];
                    $wasApplicable = $wasApplicable || $state;
                }
            }
            if ($wasApplicable) {
                $months[] = $period;
            }
            $period = (new DateTimeImmutable($period))->modify('+1 month')->format('Y-m-01');
        }
        return $months;
    }

    private function employeeWasApplicableInFY($employeeId, $fyStartYear, $throughPeriod)
    {
        $fyStart = sprintf('%04d-04-01', $fyStartYear);
        $prior = $this->conn->runSingle(
            'SELECT new_value FROM hr_tds_applicability_audit
             WHERE employee_id = ? AND effective_period < ?
             ORDER BY effective_period DESC, id DESC LIMIT 1',
            [$employeeId, $fyStart]
        );
        if ($prior && (int)$prior['new_value'] === 1) {
            return true;
        }
        return (bool)$this->conn->runSingle(
            'SELECT id FROM hr_tds_applicability_audit
             WHERE employee_id = ? AND new_value = 1
               AND effective_period >= ? AND effective_period <= ?
             LIMIT 1',
            [$employeeId, $fyStart, $throughPeriod]
        );
    }

    private function employeeApplicableAtPeriod($employeeId, $period, $currentValue)
    {
        $event = $this->conn->runSingle(
            'SELECT new_value FROM hr_tds_applicability_audit
             WHERE employee_id = ? AND effective_period <= ?
             ORDER BY effective_period DESC, id DESC LIMIT 1',
            [$employeeId, $period]
        );
        if ($event) {
            return (bool)$event['new_value'];
        }
        $futureEvent = $this->conn->runSingle(
            'SELECT old_value FROM hr_tds_applicability_audit
             WHERE employee_id = ? AND effective_period > ?
             ORDER BY effective_period, id LIMIT 1',
            [$employeeId, $period]
        );
        return $futureEvent ? (bool)$futureEvent['old_value'] : (bool)$currentValue;
    }

    private function lockedTotalThrough($employeeId, $fyStartYear, $throughPeriod)
    {
        $fyStart = sprintf('%04d-04-01', $fyStartYear);
        $row = $this->conn->runSingle(
            "SELECT COALESCE(SUM(i.tds_amount), 0.00) AS total
             FROM hr_tds_month_item i
             JOIN hr_tds_month m ON m.id = i.tds_month_id
             WHERE i.employee_id = ? AND i.status = 'LOCKED'
               AND m.payroll_period >= ? AND m.payroll_period <= ?",
            [$employeeId, $fyStart, $throughPeriod]
        );
        return $this->normalizeAmount($row['total'] ?? '0.00');
    }

    private function assertReconciliationMonthsLocked($employeeId, $fyStartYear, $throughPeriod)
    {
        $periods = $this->applicablePeriods($employeeId, $fyStartYear, $throughPeriod);
        $requiredItems = array_fill_keys($periods, true);
        $periods[] = $throughPeriod;
        foreach (array_unique($periods) as $period) {
            $row = $this->conn->runSingle(
                "SELECT i.status AS item_lock_status, i.tds_amount
                 FROM hr_tds_month m
                 LEFT JOIN hr_tds_month_item i ON i.tds_month_id = m.id AND i.employee_id = ?
                 WHERE m.payroll_period = ?",
                [$employeeId, $period]
            );
            $isLocked = $row && ($row['item_lock_status'] ?? null) === 'LOCKED';
            if (!$row || !$isLocked
                || (isset($requiredItems[$period]) && $row['tds_amount'] === null)) {
                throw new TdsConflictException('The TDS employee record for ' . $period . ' must be rostered, complete, and locked before reconciliation.');
            }
        }
    }

    public function createReconciliationRequest($employeeId, $throughPeriod, $financeTotal, $varianceReason, $userId)
    {
        $employeeId = $this->positiveId($employeeId, 'employee_id');
        $userId = $this->positiveId($userId, 'user_id');
        $throughPeriod = $this->normalizePeriod($throughPeriod);
        $financeTotal = $this->normalizeAmount($financeTotal);
        $varianceReason = trim((string)$varianceReason);
        $fyStartYear = $this->fyStartYear($throughPeriod);

        $operationLock = $this->acquireEmployeeOperationLock($employeeId);
        $this->conn->beginTrans();
        try {
            $this->conn->runQuery('SELECT id FROM tbl_employee WHERE id = ? FOR UPDATE', [$employeeId]);
            $this->assertReconciliationMonthsLocked($employeeId, $fyStartYear, $throughPeriod);
            $snapshot = $this->lockedTotalThrough($employeeId, $fyStartYear, $throughPeriod);
            $variance = $this->minorUnitsToAmount(
                $this->amountToMinorUnits($financeTotal) - $this->amountToMinorUnits($snapshot)
            );
            if ($variance !== '0.00' && $variance !== '-0.00' && $varianceReason === '') {
                throw new InvalidArgumentException('A reason is required when the finance-confirmed total differs from locked payroll TDS.');
            }
            $pendingId = $this->statusId('PENDING');
            $previous = $this->conn->runSingle(
                'SELECT id, version_no FROM hr_tds_reconciliation_request
                 WHERE employee_id = ? AND fy_start_year = ?
                 ORDER BY version_no DESC LIMIT 1 FOR UPDATE',
                [$employeeId, $fyStartYear]
            );
            $version = $previous ? (int)$previous['version_no'] + 1 : 1;
            if ($previous) {
                $this->conn->runQuery(
                    'UPDATE hr_tds_reconciliation_request SET status = ?
                     WHERE employee_id = ? AND fy_start_year = ? AND status IN (?, ?)',
                    [
                        $this->statusId('SUPERSEDED'),
                        $employeeId,
                        $fyStartYear,
                        $this->statusId('PENDING'),
                        $this->statusId('APPROVED'),
                    ]
                );
            }
            $this->conn->runQuery(
                'INSERT INTO hr_tds_reconciliation_request
                    (employee_id, fy_start_year, version_no, through_period, locked_monthly_total_snapshot,
                     finance_confirmed_total, variance_amount, variance_reason, status,
                     supersedes_request_id, submitted_by, submitted_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())',
                [
                    $employeeId,
                    $fyStartYear,
                    $version,
                    $throughPeriod,
                    $snapshot,
                    $financeTotal,
                    $variance,
                    $varianceReason !== '' ? $varianceReason : null,
                    $pendingId,
                    $previous ? (int)$previous['id'] : null,
                    $userId,
                ]
            );
            $id = (int)$this->conn->runSingle('SELECT LAST_INSERT_ID() AS id')['id'];
            $this->conn->commitTrans();
        } catch (Throwable $e) {
            $this->conn->rollbackTrans();
            throw $e;
        } finally {
            $this->releaseEmployeeOperationLock($operationLock);
        }
        return $this->getReconciliationRequest($id);
    }

    public function getReconciliationRequest($id)
    {
        $id = $this->positiveId($id, 'request_id');
        return $this->conn->runSingle(
            'SELECT r.*, s.code AS status_code, s.status AS status_name,
                    CONCAT(sub.f_name, " ", sub.l_name) AS submitted_by_name,
                    CONCAT(rev.f_name, " ", rev.l_name) AS reviewed_by_name
             FROM hr_tds_reconciliation_request r
             JOIN tbl_status s ON s.id = r.status
             JOIN tbl_users sub_user ON sub_user.id = r.submitted_by
             LEFT JOIN tbl_contact sub ON sub.id = sub_user.contact_id
             LEFT JOIN tbl_users rev_user ON rev_user.id = r.reviewed_by
             LEFT JOIN tbl_contact rev ON rev.id = rev_user.contact_id
             WHERE r.id = ?',
            [$id]
        );
    }

    public function getReconciliationRequests($employeeId, $fyStartYear)
    {
        $employeeId = $this->positiveId($employeeId, 'employee_id');
        $fyStartYear = (int)$fyStartYear;
        return $this->conn->runQuery(
            'SELECT r.*, s.code AS status_code, s.status AS status_name
             FROM hr_tds_reconciliation_request r
             JOIN tbl_status s ON s.id = r.status
             WHERE r.employee_id = ? AND r.fy_start_year = ?
             ORDER BY r.version_no DESC',
            [$employeeId, $fyStartYear]
        );
    }

    public function listReconciliationRequests(array $filters = [])
    {
        $where = [];
        $params = [];
        if (!empty($filters['employee_id'])) {
            $where[] = 'r.employee_id = ?';
            $params[] = $this->positiveId($filters['employee_id'], 'employee_id');
        }
        if (!empty($filters['fy_start_year'])) {
            $where[] = 'r.fy_start_year = ?';
            $params[] = (int)$filters['fy_start_year'];
        }
        if (isset($filters['status']) && trim((string)$filters['status']) !== '') {
            $status = strtoupper(trim((string)$filters['status']));
            if (!isset(self::STATUS_CODES[$status])) {
                throw new InvalidArgumentException('status must be PENDING, APPROVED, REJECTED, or SUPERSEDED.');
            }
            $where[] = 's.code = ?';
            $params[] = self::STATUS_CODES[$status];
        }
        if (isset($filters['search']) && trim((string)$filters['search']) !== '') {
            $where[] = '(e.emp_code LIKE ? OR CONCAT(c.f_name, " ", c.l_name) LIKE ?)';
            $search = '%' . trim((string)$filters['search']) . '%';
            $params[] = $search;
            $params[] = $search;
        }
        $query = 'SELECT r.*, s.code AS status_code, s.status AS status_name, e.emp_code,
                         CONCAT(c.f_name, " ", c.l_name) AS employee_name, ent.entity_name
                  FROM hr_tds_reconciliation_request r
                  JOIN tbl_status s ON s.id = r.status
                  JOIN tbl_employee e ON e.id = r.employee_id
                  JOIN tbl_contact c ON c.id = e.contact_id
                  JOIN tbl_entity ent ON ent.id = e.entity_id'
            . (empty($where) ? '' : ' WHERE ' . implode(' AND ', $where))
            . ' ORDER BY r.submitted_at DESC, e.emp_code';
        return $this->conn->runQuery($query, $params);
    }

    public function decideReconciliation($requestId, $decision, $reviewNote, $userId)
    {
        $requestId = $this->positiveId($requestId, 'request_id');
        $userId = $this->positiveId($userId, 'user_id');
        $decision = strtoupper(trim((string)$decision));
        if (!in_array($decision, ['APPROVED', 'REJECTED'], true)) {
            throw new InvalidArgumentException('decision must be APPROVED or REJECTED.');
        }
        $reviewNote = trim((string)$reviewNote);
        if ($decision === 'REJECTED' && $reviewNote === '') {
            throw new InvalidArgumentException('A review note is required when rejecting reconciliation.');
        }
        $lookup = $this->conn->runSingle(
            'SELECT employee_id FROM hr_tds_reconciliation_request WHERE id = ?',
            [$requestId]
        );
        if (!$lookup) {
            throw new TdsNotFoundException('TDS reconciliation request not found.');
        }
        $operationLock = $this->acquireEmployeeOperationLock((int)$lookup['employee_id']);
        $this->conn->beginTrans();
        try {
            $request = $this->conn->runSingle(
                'SELECT * FROM hr_tds_reconciliation_request WHERE id = ? FOR UPDATE',
                [$requestId]
            );
            if (!$request) {
                throw new TdsNotFoundException('TDS reconciliation request not found.');
            }
            if ((int)$request['submitted_by'] === $userId) {
                throw new TdsConflictException('The reconciliation request must be reviewed by a different user than its submitter.');
            }
            if ((int)$request['status'] !== $this->statusId('PENDING')) {
                throw new TdsConflictException('Only a pending TDS reconciliation can be reviewed.');
            }
            $this->assertReconciliationMonthsLocked(
                (int)$request['employee_id'],
                (int)$request['fy_start_year'],
                $request['through_period']
            );
            $currentTotal = $this->lockedTotalThrough(
                (int)$request['employee_id'],
                (int)$request['fy_start_year'],
                $request['through_period']
            );
            if ($this->amountToMinorUnits($currentTotal) !== $this->amountToMinorUnits($request['locked_monthly_total_snapshot'])) {
                throw new TdsConflictException('The locked TDS data changed; create a new reconciliation request.');
            }
            $newStatus = $this->statusId($decision);
            $this->conn->runQuery(
                'UPDATE hr_tds_reconciliation_request
                 SET status = ?, reviewed_by = ?, reviewed_at = NOW(), review_note = ?
                 WHERE id = ? AND status = ?',
                [$newStatus, $userId, $reviewNote !== '' ? $reviewNote : null, $requestId, $this->statusId('PENDING')]
            );
            $this->conn->commitTrans();
        } catch (Throwable $e) {
            $this->conn->rollbackTrans();
            throw $e;
        } finally {
            $this->releaseEmployeeOperationLock($operationLock);
        }
        return $this->getReconciliationRequest($requestId);
    }

    public function getLockedDeduction($employeeId, $period)
    {
        $employeeId = $this->positiveId($employeeId, 'employee_id');
        $period = $this->normalizePeriod($period);
        $month = $this->conn->runSingle(
            'SELECT id, status FROM hr_tds_month WHERE payroll_period = ?',
            [$period]
        );
        if (!$month) {
            throw new TdsConflictException('The TDS month must exist before payroll can read its deduction.');
        }
        $item = $this->conn->runSingle(
            'SELECT tds_amount, status FROM hr_tds_month_item WHERE tds_month_id = ? AND employee_id = ?',
            [(int)$month['id'], $employeeId]
        );
        if (!$item) {
            $employee = $this->conn->runSingle('SELECT tds_applicable FROM tbl_employee WHERE id = ?', [$employeeId]);
            $applicable = $employee
                ? $this->employeeApplicableAtPeriod($employeeId, $period, (int)$employee['tds_applicable'])
                : false;
            if (!$applicable) {
                return ['employee_id' => $employeeId, 'payroll_period' => $period, 'tds_amount' => '0.00'];
            }
            throw new TdsConflictException('The applicable employee is missing from this TDS month roster.');
        }
        if ($item['status'] !== 'LOCKED') {
            throw new TdsConflictException('The employee TDS record must be locked before payroll can read its deduction.');
        }
        if ($item['tds_amount'] !== null) {
            return ['employee_id' => $employeeId, 'payroll_period' => $period, 'tds_amount' => $item['tds_amount']];
        }
        throw new TdsConflictException('The locked TDS employee record has no completed deduction.');
    }

    public function setEmployeeApplicability($employeeId, $applicable, $reason, $userId)
    {
        $employeeId = $this->positiveId($employeeId, 'employee_id');
        $userId = $this->positiveId($userId, 'user_id');
        if (!in_array($applicable, [true, false, 1, 0, '1', '0'], true)) {
            throw new InvalidArgumentException('tds_applicable must be a boolean value.');
        }
        $newValue = (int)(bool)$applicable;
        $reason = trim((string)$reason);
        if ($reason === '') {
            throw new InvalidArgumentException('A reason is required when changing TDS applicability.');
        }
        return $this->withPayrollLocks([$employeeId], function () use ($employeeId, $newValue, $reason, $userId) {
            return $this->setEmployeeApplicabilityGuarded($employeeId, $newValue, $reason, $userId);
        });
    }

    private function setEmployeeApplicabilityGuarded($employeeId, $newValue, $reason, $userId)
    {
        $operationLock = $this->acquireEmployeeOperationLock($employeeId);
        $this->conn->beginTrans();
        try {
            $employee = $this->conn->runSingle(
                'SELECT id, tds_applicable FROM tbl_employee WHERE id = ? FOR UPDATE',
                [$employeeId]
            );
            if (!$employee) {
                throw new TdsNotFoundException('Employee not found.');
            }
            $oldValue = (int)$employee['tds_applicable'];
            if ($oldValue === $newValue) {
                $this->conn->commitTrans();
                return ['employee_id' => $employeeId, 'tds_applicable' => (bool)$newValue, 'changed' => false];
            }
            $period = $this->currentTdsPeriod();
            $lockedItem = $this->conn->runSingle(
                "SELECT i.status
                 FROM hr_tds_month m
                 JOIN hr_tds_month_item i ON i.tds_month_id = m.id
                 WHERE m.payroll_period = ? AND i.employee_id = ?",
                [$period, $employeeId]
            );
            if ($lockedItem && $lockedItem['status'] === 'LOCKED') {
                $period = (new DateTimeImmutable($period))->modify('+1 month')->format('Y-m-01');
            }
            PayrollInputGuard::assertNoLockedPayslipFrom($this->conn, $employeeId, $period, 'TDS applicability');
            $this->conn->runQuery(
                'UPDATE tbl_employee SET tds_applicable = ?, updatedBy = ? WHERE id = ?',
                [$newValue, $userId, $employeeId]
            );
            $this->conn->runQuery(
                'INSERT INTO hr_tds_applicability_audit
                    (employee_id, old_value, new_value, effective_period, reason, changed_by)
                 VALUES (?, ?, ?, ?, ?, ?)',
                [$employeeId, $oldValue, $newValue, $period, $reason, $userId]
            );
            $this->conn->commitTrans();
        } catch (Throwable $e) {
            $this->conn->rollbackTrans();
            throw $e;
        } finally {
            $this->releaseEmployeeOperationLock($operationLock);
        }
        return ['employee_id' => $employeeId, 'tds_applicable' => (bool)$newValue, 'changed' => true];
    }

    private function currentTdsPeriod()
    {
        return (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-01');
    }

    public function assertEmployeeReconciledForExit($employeeId, $exitDate)
    {
        $employeeId = $this->positiveId($employeeId, 'employee_id');
        $exitDate = trim((string)$exitDate);
        if ($exitDate === '') {
            $employee = $this->conn->runSingle('SELECT tds_applicable FROM tbl_employee WHERE id = ?', [$employeeId]);
            $history = $this->conn->runSingle(
                'SELECT id FROM hr_tds_applicability_audit WHERE employee_id = ? AND new_value = 1 LIMIT 1',
                [$employeeId]
            );
            $tdsHistory = $this->conn->runSingle(
                'SELECT id FROM hr_tds_month_item WHERE employee_id = ? LIMIT 1',
                [$employeeId]
            );
            if (($employee && (int)$employee['tds_applicable'] === 1) || $history || $tdsHistory) {
                throw new TdsReconciliationRequiredException(
                    $employeeId,
                    null,
                    0,
                    'A valid employee exit_date is required before checking TDS reconciliation.'
                );
            }
            return true;
        }
        $exit = DateTimeImmutable::createFromFormat('!Y-m-d', $exitDate);
        if (!$exit || $exit->format('Y-m-d') !== $exitDate) {
            throw new InvalidArgumentException('Employee exit_date must be a valid YYYY-MM-DD date.');
        }
        $period = $exit->format('Y-m-01');
        $fyStartYear = $this->fyStartYear($period);
        $fyStart = sprintf('%04d-04-01', $fyStartYear);
        $applicableHistory = $this->employeeWasApplicableInFY($employeeId, $fyStartYear, $period);
        $employee = $this->conn->runSingle(
            'SELECT tds_applicable FROM tbl_employee WHERE id = ?',
            [$employeeId]
        );
        $monthlyHistory = $this->conn->runSingle(
            'SELECT i.id FROM hr_tds_month_item i
             JOIN hr_tds_month m ON m.id = i.tds_month_id
             WHERE i.employee_id = ? AND m.fy_start_year = ? LIMIT 1',
            [$employeeId, $fyStartYear]
        );
        $applicableAtExit = $employee
            ? $this->employeeApplicableAtPeriod($employeeId, $period, (int)$employee['tds_applicable'])
            : false;
        if (!$applicableAtExit && !$applicableHistory && !$monthlyHistory) {
            return true;
        }

        $this->assertReconciliationMonthsLocked($employeeId, $fyStartYear, $period);
        $snapshot = $this->lockedTotalThrough($employeeId, $fyStartYear, $period);
        $approvedId = $this->statusId('APPROVED');
        $request = $this->conn->runSingle(
            'SELECT id FROM hr_tds_reconciliation_request
             WHERE employee_id = ? AND fy_start_year = ? AND through_period = ?
               AND status = ? AND locked_monthly_total_snapshot = ?
               AND version_no = (
                   SELECT MAX(r2.version_no) FROM hr_tds_reconciliation_request r2
                   WHERE r2.employee_id = ? AND r2.fy_start_year = ?
               )
             LIMIT 1',
            [$employeeId, $fyStartYear, $period, $approvedId, $snapshot, $employeeId, $fyStartYear]
        );
        if (!$request) {
            throw new TdsReconciliationRequiredException(
                $employeeId,
                $period,
                $fyStartYear,
                'Employee TDS reconciliation must be Finance-approved through ' . $period . ' before inactivation.'
            );
        }
        return true;
    }

    public function importMonthAmounts($period, array $amountsByEmployeeId, $uploadedFilename, $userId, array &$skipped = [])
    {
        $period = $this->normalizePeriod($period);
        $userId = $this->positiveId($userId, 'user_id');
        $filename = basename((string)$uploadedFilename);
        $employeeIds = [];
        foreach (array_keys($amountsByEmployeeId) as $employeeId) {
            $employeeIds[] = $this->positiveId($employeeId, 'employee_id');
        }
        return $this->withPayrollLocks($employeeIds, function () use ($period, $amountsByEmployeeId, $filename, $userId, &$skipped) {
            return $this->importMonthAmountsGuarded($period, $amountsByEmployeeId, $filename, $userId, $skipped);
        });
    }

    private function importMonthAmountsGuarded($period, array $amountsByEmployeeId, $filename, $userId, array &$skipped)
    {
        $operationLocks = $this->acquireEmployeeOperationLocks(array_keys($amountsByEmployeeId));
        $this->conn->beginTrans();
        try {
            $month = $this->conn->runSingle(
                'SELECT id, status FROM hr_tds_month WHERE payroll_period = ? FOR UPDATE',
                [$period]
            );
            if (!$month) {
                throw new TdsNotFoundException('TDS month not found. Refresh the month before importing.');
            }
            $roster = $this->conn->runQuery(
                'SELECT i.id AS item_id, i.employee_id, i.tds_amount, i.status
                 FROM hr_tds_month_item i
                 WHERE i.tds_month_id = ? FOR UPDATE',
                [(int)$month['id']]
            );
            $expected = [];
            foreach ($roster as $row) {
                $expected[(int)$row['employee_id']] = $row;
            }
            $unrosteredEligible = $this->conn->runSingle(
                'SELECT COUNT(*) AS missing_count
                 FROM tbl_employee e
                 WHERE e.emp_status = 1 AND e.tds_applicable = 1
                   AND NOT EXISTS (
                       SELECT 1 FROM hr_payslip p
                       WHERE p.employee_id = e.id AND p.payroll_period = ? AND p.status = \'LOCKED\'
                   )
                   AND NOT EXISTS (
                       SELECT 1 FROM hr_tds_month_item i
                       WHERE i.tds_month_id = ? AND i.employee_id = e.id
                   )',
                [$period, (int)$month['id']]
            );
            if ((int)$unrosteredEligible['missing_count'] > 0) {
                throw new TdsConflictException('The employee roster changed; refresh it and download a new workbook before importing.');
            }
            if (count($amountsByEmployeeId) !== count($expected)
                || array_diff_key($expected, $amountsByEmployeeId)
                || array_diff_key($amountsByEmployeeId, $expected)) {
                throw new TdsConflictException('Uploaded employees do not exactly match the refreshed month roster.');
            }
            $eligibleAmounts = [];
            foreach ($amountsByEmployeeId as $employeeId => $amount) {
                if (PayrollInputGuard::isMonthLocked($this->conn, (int)$employeeId, $period)) {
                    $skipped[] = [
                        'employee_id' => (int)$employeeId,
                        'reason' => 'Unlock the employee payslip for ' . $period . ' before changing TDS.',
                    ];
                    continue;
                }
                if ($expected[(int)$employeeId]['status'] === 'LOCKED') {
                    throw new TdsConflictException('Excel data cannot be imported because one or more employee TDS records are individually locked.');
                }
                $eligibleAmounts[$employeeId] = $amount;
            }
            foreach ($eligibleAmounts as $employeeId => $amount) {
                $employeeId = $this->positiveId($employeeId, 'employee_id');
                $amount = $this->normalizeAmount($amount);
                $item = $expected[$employeeId];
                $this->conn->runQuery(
                    "UPDATE hr_tds_month_item
                     SET tds_amount = ?, source = 'EXCEL_IMPORT', updated_by = ?
                     WHERE id = ?",
                    [$amount, $userId, (int)$item['item_id']]
                );
                $this->conn->runQuery(
                    "INSERT INTO hr_tds_month_item_audit
                        (month_item_id, old_amount, new_amount, change_source, change_reason, changed_by)
                     VALUES (?, ?, ?, 'EXCEL_IMPORT', ?, ?)",
                    [
                        (int)$item['item_id'],
                        $item['tds_amount'],
                        $amount,
                        'Excel import: ' . $filename,
                        $userId,
                    ]
                );
            }
            $this->conn->runQuery(
                "INSERT INTO hr_tds_import_batch
                    (tds_month_id, uploaded_filename, status, row_count, imported_count, created_by)
                 VALUES (?, ?, 'IMPORTED', ?, ?, ?)",
                [(int)$month['id'], $filename, count($amountsByEmployeeId), count($eligibleAmounts), $userId]
            );
            $this->conn->commitTrans();
        } catch (Throwable $e) {
            $this->conn->rollbackTrans();
            throw $e;
        } finally {
            $this->releaseEmployeeOperationLocks($operationLocks);
        }
        return $this->getMonth($period);
    }

    public function recordRejectedImport($period, $filename, array $errors, $userId)
    {
        $period = $this->normalizePeriod($period);
        $userId = $this->positiveId($userId, 'user_id');
        $month = $this->conn->runSingle('SELECT id FROM hr_tds_month WHERE payroll_period = ?', [$period]);
        if (!$month) {
            return false;
        }
        $this->conn->insert(
            "INSERT INTO hr_tds_import_batch
                (tds_month_id, uploaded_filename, status, row_count, imported_count, error_report, created_by)
             VALUES (?, ?, 'REJECTED', ?, 0, ?, ?)",
            [
                (int)$month['id'],
                basename((string)$filename),
                count($errors),
                json_encode($errors),
                $userId,
            ],
            'Rejected TDS import recorded'
        );
        return true;
    }
}
