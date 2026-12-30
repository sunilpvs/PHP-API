<?php

require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/DbController.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/Logger.php';
require_once __DIR__ . '/payslips/PayrollInputGuard.php';

class EmployeeAdvanceOutstandingException extends Exception
{
    public $advances;

    public function __construct(array $advances)
    {
        $this->advances = $advances;
        parent::__construct('Employee has outstanding salary advances.');
    }
}

class AdvanceImportValidationException extends InvalidArgumentException
{
    public $errors;

    public function __construct(array $errors)
    {
        $this->errors = $errors;
        parent::__construct('The import contains validation errors; no rows were committed.');
    }
}

class AdvanceConflictException extends RuntimeException
{
}

class AdvanceNotFoundException extends RuntimeException
{
}

class AdvanceMonthNotLockedException extends RuntimeException
{
}

class Advance
{
    private $conn;
    private $logger;

    public function __construct()
    {
        $this->conn = new DBController();
        $config = parse_ini_file($_SERVER['DOCUMENT_ROOT'] . '/app.ini', true);
        $debugMode = isset($config['generic']['DEBUG_MODE']) && in_array(strtolower($config['generic']['DEBUG_MODE']), ['1', 'true'], true);
        $this->logger = new Logger($debugMode, $_SERVER['DOCUMENT_ROOT'] . '/logs');
    }

    private function getOrCreateMonthForUpdate($period, $userId)
    {
        $this->conn->runQuery(
            'INSERT IGNORE INTO hr_advance_month (payroll_period, status, source_type, created_by)
             VALUES (?, \'OPEN\', \'LIVE\', ?)',
            [$period, (int)$userId]
        );
        $month = $this->conn->runSingle(
            'SELECT id, status, source_type FROM hr_advance_month WHERE payroll_period = ? FOR UPDATE',
            [$period]
        );
        if (!$month) {
            throw new Exception('Unable to create or load the payroll month.');
        }
        return $month;
    }

    public static function acquireEmployeeOperationLock($conn, $employeeId)
    {
        $lockName = 'hr_advance_employee_' . (int)$employeeId;
        $result = $conn->runSingle('SELECT GET_LOCK(?, 10) AS acquired', [$lockName]);
        if ((int)($result['acquired'] ?? 0) !== 1) {
            throw new Exception('Employee advance records are busy; retry the request.');
        }
        return $lockName;
    }

    public static function releaseEmployeeOperationLock($conn, $lockName)
    {
        if ($lockName !== null) {
            $conn->runSingle('SELECT RELEASE_LOCK(?) AS released', [$lockName]);
        }
    }

    private function withPayrollLocks(array $employeeIds, callable $operation)
    {
        $ids = array_values(array_unique(array_map('intval', $employeeIds)));
        sort($ids, SORT_NUMERIC);
        $locks = [];
        try {
            foreach ($ids as $employeeId) {
                $locks[] = PayrollInputGuard::acquireEmployeeLock($this->conn, $employeeId);
            }
            return $operation(array_fill_keys($ids, true));
        } finally {
            foreach (array_reverse($locks) as $lock) {
                PayrollInputGuard::releaseEmployeeLock($this->conn, $lock);
            }
        }
    }

    private function employeeIdForAdvance($advanceId)
    {
        $row = $this->conn->runSingle('SELECT employee_id FROM hr_employee_advance WHERE id = ?', [$advanceId]);
        if (!$row) {
            throw new AdvanceNotFoundException('Advance not found.');
        }
        return (int)$row['employee_id'];
    }

    private function blockingPayslipPeriod($employeeId, $period)
    {
        $row = $this->conn->runSingle(
            "SELECT payroll_period FROM hr_payslip
             WHERE employee_id = ? AND status = 'LOCKED' AND payroll_period >= ?
             ORDER BY payroll_period LIMIT 1",
            [$employeeId, $period]
        );
        return $row ? $row['payroll_period'] : null;
    }

    private function assertAdvanceOpen($employeeId, $period)
    {
        PayrollInputGuard::assertNoLockedPayslipFrom($this->conn, (int)$employeeId, $period, 'advance');
    }

    private function advanceCandidates($period, $includeOpen)
    {
        $rows = $this->conn->runQuery(
            'SELECT DISTINCT a.employee_id FROM hr_employee_advance a
             WHERE ' . ($includeOpen ? "a.status = 'OPEN' OR " : '') . 'EXISTS (
                 SELECT 1 FROM hr_advance_month_item i
                 JOIN hr_advance_month m ON m.id = i.advance_month_id
                 WHERE i.advance_id = a.id AND m.payroll_period = ?
             ) ORDER BY a.employee_id',
            [$period]
        );
        return array_column($rows, 'employee_id');
    }

    public function getEmployeeAdvances($employeeId)
    {
        $employeeId = $this->positiveId($employeeId, 'employee_id');
        $rows = $this->conn->runQuery(
            'SELECT a.* FROM hr_employee_advance a WHERE a.employee_id = ? ORDER BY a.advance_date DESC, a.id DESC',
            [$employeeId]
        );
        foreach ($rows as &$row) {
            $row['current_balance'] = $this->centsToAmount($this->getBalanceCents((int)$row['id']));
            $row['current_emi'] = $this->getEffectiveEmi((int)$row['id'], date('Y-m-01'));
        }
        unset($row);
        return $rows;
    }

    public function getAllEmployeeAdvances(array $filters = [])
    {
        $currentPeriod = date('Y-m-01');
        $filter = $this->buildEmployeeAdvanceFilters($filters);
        $params = array_merge([$currentPeriod, $currentPeriod], $filter['params']);
        return $this->conn->runQuery(
            'SELECT a.*, e.emp_code, e.old_emp_code, e.entity_id, ent.entity_name,
                    c.f_name AS first_name, c.l_name AS last_name,
                    concat(c.f_name, \' \', c.l_name) AS employee_name,
                    a.tracking_opening_balance
                      - COALESCE((
                          SELECT SUM(i.deduction_amount + i.correction_amount)
                          FROM hr_advance_month_item i
                          JOIN hr_advance_month m ON m.id = i.advance_month_id
                          WHERE i.advance_id = a.id AND m.status = \'LOCKED\'
                            AND i.status = \'LOCKED\'
                            AND m.payroll_period >= a.tracking_start_period
                      ), 0)
                      - COALESCE((
                          SELECT SUM(r.amount)
                          FROM hr_advance_principal_repayment r
                          WHERE r.advance_id = a.id
                            AND r.applied_period >= a.tracking_start_period
                      ), 0) AS current_balance,
                    (
                        SELECT t.monthly_emi
                        FROM hr_advance_emi_terms t
                        WHERE t.advance_id = a.id
                          AND t.effective_from_period <= ?
                          AND (t.effective_to_period IS NULL OR t.effective_to_period >= ?)
                        ORDER BY t.effective_from_period DESC
                        LIMIT 1
                    ) AS current_emi
             FROM hr_employee_advance a
             JOIN tbl_employee e ON e.id = a.employee_id
             JOIN tbl_contact c ON c.id = e.contact_id
             LEFT JOIN tbl_entity ent ON ent.id = e.entity_id
             WHERE 1 = 1' . $filter['sql'] .
                ' ORDER BY e.emp_code, a.advance_date DESC, a.id DESC',
            $params
        );
    }

    public function getAdvanceDetails($advanceId)
    {
        $advanceId = $this->positiveId($advanceId, 'advance_id');
        $advance = $this->conn->runSingle('SELECT * FROM hr_employee_advance WHERE id = ?', [$advanceId]);
        if (!$advance) {
            throw new AdvanceNotFoundException('Advance not found.');
        }

        $advance['current_balance'] = $this->centsToAmount($this->getBalanceCents($advanceId));
        $advance['emi_terms'] = $this->conn->runQuery(
            'SELECT id, monthly_emi, effective_from_period, effective_to_period, reason, created_by, created_at
             FROM hr_advance_emi_terms WHERE advance_id = ? ORDER BY effective_from_period',
            [$advanceId]
        );
        $advance['principal_repayments'] = $this->conn->runQuery(
            'SELECT id, repayment_date, amount, reason, applied_period, import_batch_id, created_by, created_at
             FROM hr_advance_principal_repayment WHERE advance_id = ? ORDER BY repayment_date, id',
            [$advanceId]
        );
        $advance['monthly_history'] = $this->conn->runQuery(
            'SELECT m.payroll_period, m.status, m.source_type,
                    i.status AS item_lock_status, i.locked_by AS item_locked_by_id, i.locked_at AS item_locked_at,
                    i.emi_amount, i.deduction_amount, i.action,
                    i.reason, i.correction_amount, i.correction_reason,
                    (SELECT MIN(p.payroll_period) FROM hr_payslip p
                     WHERE p.employee_id = ? AND p.status = \'LOCKED\'
                       AND p.payroll_period >= m.payroll_period) AS payslip_blocking_period
             FROM hr_advance_month_item i
             JOIN hr_advance_month m ON m.id = i.advance_month_id
             WHERE i.advance_id = ?
             ORDER BY m.payroll_period',
            [(int)$advance['employee_id'], $advanceId]
        );
        foreach ($advance['monthly_history'] as &$history) {
            $history['payslip_locked'] = $history['payslip_blocking_period'] === $history['payroll_period'];
        }
        unset($history);
        return $advance;
    }

    public function getOutstandingAdvances($employeeId)
    {
        $employeeId = $this->positiveId($employeeId, 'employee_id');
        $rows = $this->conn->runQuery(
            'SELECT id, advance_ref, original_principal, advance_date, status
             FROM hr_employee_advance WHERE employee_id = ? ORDER BY advance_date, id',
            [$employeeId]
        );
        $outstanding = [];
        foreach ($rows as $row) {
            $balance = $this->getBalanceCents((int)$row['id']);
            if ($balance > 0) {
                $row['balance'] = $this->centsToAmount($balance);
                $outstanding[] = $row;
            }
        }
        return $outstanding;
    }

    public function createAdvance(array $data, $userId)
    {
        $employeeId = $this->positiveId($data['employee_id'] ?? null, 'employee_id');
        $advanceDate = $this->validDate($data['advance_date'] ?? null, 'advance_date');
        return $this->withPayrollLocks([$employeeId], function () use ($data, $userId, $employeeId, $advanceDate) {
            $this->assertAdvanceOpen($employeeId, $this->monthStart($advanceDate));
            return $this->createAdvanceGuarded($data, $userId);
        });
    }

    private function createAdvanceGuarded(array $data, $userId)
    {
        $employeeId = $this->positiveId($data['employee_id'] ?? null, 'employee_id');
        $advanceDate = $this->validDate($data['advance_date'] ?? null, 'advance_date');
        $principalCents = $this->amountToCents($data['original_principal'] ?? null, 'original_principal');
        $emiCents = $this->amountToCents($data['monthly_emi'] ?? null, 'monthly_emi');
        $effectivePeriod = $this->validPeriod($data['effective_from_period'] ?? null);
        $reason = $this->optionalText($data['reason'] ?? null, 500);
        $notes = $this->optionalText($data['notes'] ?? null, 1000);
        if ($principalCents <= 0 || $emiCents <= 0) {
            throw new InvalidArgumentException('Principal and monthly EMI must be greater than zero.');
        }
        if ($effectivePeriod < $this->monthStart($advanceDate)) {
            throw new InvalidArgumentException('The first EMI period cannot be before the advance date month.');
        }

        $lockName = self::acquireEmployeeOperationLock($this->conn, $employeeId);
        $inTransaction = false;
        try {
            $this->conn->beginTrans();
            $inTransaction = true;
            $employee = $this->conn->runSingle('SELECT emp_status FROM tbl_employee WHERE id = ? FOR UPDATE', [$employeeId]);
            if (!$employee) {
                throw new InvalidArgumentException('Employee not found.');
            }
            if ((int)$employee['emp_status'] === 2) {
                throw new InvalidArgumentException('An inactive employee cannot receive a new advance.');
            }
            $month = $this->getOrCreateMonthForUpdate($effectivePeriod, $userId);
            if ($month['status'] === 'LOCKED') {
                throw new InvalidArgumentException('An advance cannot start in a locked month.');
            }

            $advanceRef = trim((string)($data['advance_ref'] ?? ''));
            if ($advanceRef === '') {
                $advanceRef = 'ADV-' . strtoupper(bin2hex(random_bytes(6)));
            }
            if (strlen($advanceRef) > 64) {
                throw new InvalidArgumentException('advance_ref cannot exceed 64 characters.');
            }

            $this->conn->runQuery(
                'INSERT INTO hr_employee_advance
                    (advance_ref, employee_id, advance_date, original_principal, tracking_start_period,
                     tracking_opening_balance, status, notes, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, \'OPEN\', ?, ?)',
                [
                    $advanceRef,
                    $employeeId,
                    $advanceDate,
                    $this->centsToAmount($principalCents),
                    $this->monthStart($advanceDate),
                    $this->centsToAmount($principalCents),
                    $notes,
                    (int)$userId
                ]
            );
            $advanceId = (int)$this->conn->runSingle('SELECT LAST_INSERT_ID() AS id')['id'];
            $this->conn->runQuery(
                'INSERT INTO hr_advance_emi_terms
                    (advance_id, monthly_emi, effective_from_period, reason, created_by)
                 VALUES (?, ?, ?, ?, ?)',
                [$advanceId, $this->centsToAmount($emiCents), $effectivePeriod, $reason, (int)$userId]
            );
            $this->conn->commitTrans();
            $inTransaction = false;
            return $this->getAdvanceDetails($advanceId);
        } catch (Exception $e) {
            if ($inTransaction) {
                $this->conn->rollbackTrans();
            }
            throw $e;
        } finally {
            self::releaseEmployeeOperationLock($this->conn, $lockName);
        }
    }

    public function addEmiTerm($advanceId, array $data, $userId)
    {
        $advanceId = $this->positiveId($advanceId, 'advance_id');
        $period = $this->validPeriod($data['effective_from_period'] ?? null);
        $employeeId = $this->employeeIdForAdvance($advanceId);
        return $this->withPayrollLocks([$employeeId], function () use ($advanceId, $data, $userId, $employeeId, $period) {
            $this->assertAdvanceOpen($employeeId, $period);
            return $this->addEmiTermGuarded($advanceId, $data, $userId);
        });
    }

    private function addEmiTermGuarded($advanceId, array $data, $userId)
    {
        $advanceId = $this->positiveId($advanceId, 'advance_id');
        $emiCents = $this->amountToCents($data['monthly_emi'] ?? null, 'monthly_emi');
        $period = $this->validPeriod($data['effective_from_period'] ?? null);
        $reason = $this->optionalText($data['reason'] ?? null, 500);
        if ($emiCents <= 0) {
            throw new InvalidArgumentException('monthly_emi must be greater than zero.');
        }

        $inTransaction = false;
        try {
            $this->conn->beginTrans();
            $inTransaction = true;
            $month = $this->getOrCreateMonthForUpdate($period, $userId);
            if ($month['status'] === 'LOCKED') {
                throw new InvalidArgumentException('An EMI term cannot start in a locked month.');
            }
            $advance = $this->conn->runSingle(
                'SELECT employee_id, status FROM hr_employee_advance WHERE id = ? FOR UPDATE',
                [$advanceId]
            );
            if (!$advance) {
                throw new InvalidArgumentException('Advance not found.');
            }
            if ($advance['status'] !== 'OPEN') {
                throw new InvalidArgumentException('A closed advance cannot receive a new EMI term.');
            }
            $latestTerm = $this->conn->runSingle(
                'SELECT id, effective_from_period, monthly_emi FROM hr_advance_emi_terms
                 WHERE advance_id = ? ORDER BY effective_from_period DESC LIMIT 1 FOR UPDATE',
                [$advanceId]
            );
            if ($latestTerm && $period <= $latestTerm['effective_from_period']) {
                throw new InvalidArgumentException('New EMI terms must start after the latest existing term.');
            }
            if ($latestTerm) {
                $this->conn->runQuery(
                    'UPDATE hr_advance_emi_terms SET effective_to_period = DATE_SUB(?, INTERVAL 1 DAY)
                     WHERE id = ?',
                    [$period, $latestTerm['id']]
                );
            }
            $this->conn->runQuery(
                'INSERT INTO hr_advance_emi_terms
                    (advance_id, monthly_emi, effective_from_period, reason, created_by)
                 VALUES (?, ?, ?, ?, ?)',
                [$advanceId, $this->centsToAmount($emiCents), $period, $reason, (int)$userId]
            );
            $item = $this->conn->runSingle(
                'SELECT id, action, deduction_amount, status FROM hr_advance_month_item
                 WHERE advance_month_id = ? AND advance_id = ? FOR UPDATE',
                [$month['id'], $advanceId]
            );
            if ($item && $item['status'] !== 'OPEN') {
                throw new AdvanceConflictException('A locked advance record cannot receive updated EMI terms. Unlock the individual record first.');
            }
            if ($item) {
                $deductionCents = $this->amountToCents($item['deduction_amount'], 'deduction_amount');
                if ($item['action'] === 'DEDUCT'
                    && $latestTerm
                    && $deductionCents === $this->amountToCents($latestTerm['monthly_emi'], 'monthly_emi')) {
                    $deductionCents = min($emiCents, $this->getBalanceCents($advanceId, $period));
                }
                $this->conn->runQuery(
                    'UPDATE hr_advance_month_item SET emi_amount = ?, deduction_amount = ? WHERE id = ?',
                    [$this->centsToAmount($emiCents), $this->centsToAmount($deductionCents), $item['id']]
                );
            }
            $this->conn->commitTrans();
            $inTransaction = false;
            return $this->getAdvanceDetails($advanceId);
        } catch (Exception $e) {
            if ($inTransaction) {
                $this->conn->rollbackTrans();
            }
            throw $e;
        }
    }

    public function previewMonth($period, $userId, array &$skipped = [])
    {
        $period = $this->validPeriod($period);
        return $this->withPayrollLocks($this->advanceCandidates($period, true), function ($guarded) use ($period, $userId, &$skipped) {
            return $this->previewMonthGuarded($period, $userId, $guarded, $skipped);
        });
    }

    private function previewMonthGuarded($period, $userId, array $guarded, array &$skipped)
    {
        $period = $this->validPeriod($period);
        $inTransaction = false;
        try {
            $this->conn->beginTrans();
            $inTransaction = true;
            $this->conn->runQuery(
                'INSERT IGNORE INTO hr_advance_month (payroll_period, status, source_type, created_by)
                 VALUES (?, \'OPEN\', \'LIVE\', ?)',
                [$period, (int)$userId]
            );
            $month = $this->conn->runSingle(
                'SELECT id, status, source_type FROM hr_advance_month WHERE payroll_period = ? FOR UPDATE',
                [$period]
            );
            if ($month['status'] === 'LOCKED') {
                $this->conn->commitTrans();
                $inTransaction = false;
                return $this->getMonth($period);
            }
            if ($month['source_type'] !== 'LIVE') {
                throw new InvalidArgumentException('Historical imported months cannot be edited.');
            }

            $advances = $this->conn->runQuery(
                'SELECT id, employee_id FROM hr_employee_advance WHERE status = \'OPEN\' ORDER BY id'
            );
            foreach ($advances as $advanceRow) {
                $advanceId = (int)$advanceRow['id'];
                if ($this->getBalanceCents($advanceId, $period) <= 0) {
                    continue;
                }
                $term = $this->getTermRow($advanceId, $period);
                if (!$term) {
                    continue;
                }
                $existing = $this->conn->runSingle(
                    'SELECT id FROM hr_advance_month_item WHERE advance_month_id = ? AND advance_id = ?',
                    [$month['id'], $advanceId]
                );
                if ($existing) {
                    continue;
                }
                $employeeId = (int)$advanceRow['employee_id'];
                $blocking = isset($guarded[$employeeId]) ? $this->blockingPayslipPeriod($employeeId, $period) : null;
                if (!isset($guarded[$employeeId]) || $blocking !== null) {
                    $skipped[] = [
                        'employee_id' => $employeeId,
                        'advance_id' => $advanceId,
                        'reason' => $blocking !== null
                            ? 'Unlock the employee payslip for ' . $blocking . ' before changing advance.'
                            : 'Advance roster changed during the operation. Refresh and retry.',
                    ];
                    continue;
                }
                $balanceCents = $this->getBalanceCents($advanceId, $period);
                $emiCents = $this->amountToCents($term['monthly_emi'], 'monthly_emi');
                $this->conn->runQuery(
                    'INSERT INTO hr_advance_month_item
                        (advance_month_id, advance_id, emi_amount, deduction_amount, action, created_by)
                     VALUES (?, ?, ?, ?, \'DEDUCT\', ?)',
                    [
                        $month['id'],
                        $advanceId,
                        $term['monthly_emi'],
                        $this->centsToAmount(min($emiCents, $balanceCents)),
                        (int)$userId
                    ]
                );
            }
            $this->conn->commitTrans();
            $inTransaction = false;
            return $this->getMonth($period);
        } catch (Exception $e) {
            if ($inTransaction) {
                $this->conn->rollbackTrans();
            }
            throw $e;
        }
    }

    public function getMonth($period)
    {
        $period = $this->validPeriod($period);
        $month = $this->conn->runSingle(
            'SELECT m.*, CONCAT(c.f_name, \' \', c.l_name) AS locked_by_name,
                    m.locked_by AS locked_by_id
             FROM hr_advance_month m
             LEFT JOIN tbl_users u ON u.id = m.locked_by
             LEFT JOIN tbl_contact c ON c.id = u.contact_id
             WHERE m.payroll_period = ?',
            [$period]
        );
        if (!$month) {
            return null;
        }
        $items = $this->conn->runQuery(
            'SELECT i.*, i.status AS item_lock_status, i.locked_by AS item_locked_by_id,
                    CONCAT(lock_contact.f_name, \' \', lock_contact.l_name) AS item_locked_by,
                    a.advance_ref, a.employee_id, e.emp_code, e.old_emp_code,
                    c.f_name AS first_name, c.l_name AS last_name,
                    (SELECT MIN(p.payroll_period) FROM hr_payslip p
                     WHERE p.employee_id = a.employee_id AND p.status = \'LOCKED\'
                       AND p.payroll_period >= ?) AS payslip_blocking_period
             FROM hr_advance_month_item i
             JOIN hr_employee_advance a ON a.id = i.advance_id
             JOIN tbl_employee e ON e.id = a.employee_id
             JOIN tbl_contact c ON c.id = e.contact_id
             LEFT JOIN tbl_users lock_user ON lock_user.id = i.locked_by
             LEFT JOIN tbl_contact lock_contact ON lock_contact.id = lock_user.contact_id
             WHERE i.advance_month_id = ?
             ORDER BY e.emp_code, a.advance_ref',
            [$period, $month['id']]
        );
        foreach ($items as &$item) {
            $item['payslip_locked'] = $item['payslip_blocking_period'] === $period;
            $item['balance_as_of_period'] = $this->centsToAmount(
                $this->getBalanceCents((int)$item['advance_id'], $period)
            );
        }
        unset($item);
        $month['items'] = $items;
        return $month;
    }

    public function getMonthItemLockHistory($period, $advanceId)
    {
        $period = $this->validPeriod($period);
        $advanceId = $this->positiveId($advanceId, 'advance_id');
        $item = $this->conn->runSingle(
            'SELECT i.id AS item_id, i.advance_id, a.advance_ref, a.employee_id, e.emp_code,
                    NULLIF(CONCAT_WS(\' \', c.f_name, c.l_name), \'\') AS employee_name,
                    m.payroll_period, m.source_type
             FROM hr_advance_month_item i
             JOIN hr_advance_month m ON m.id = i.advance_month_id
             JOIN hr_employee_advance a ON a.id = i.advance_id
             JOIN tbl_employee e ON e.id = a.employee_id
             LEFT JOIN tbl_contact c ON c.id = e.contact_id
             WHERE m.payroll_period = ? AND i.advance_id = ?',
            [$period, $advanceId]
        );
        if (!$item) {
            throw new AdvanceNotFoundException('No monthly item exists for this advance.');
        }

        $history = $this->conn->runQuery(
            'SELECT h.id AS audit_id, h.action, h.old_status, h.new_status, h.reason,
                    h.acted_by AS actor_id,
                    NULLIF(CONCAT_WS(\' \', c.f_name, c.l_name), \'\') AS actor_name,
                    h.acted_at AS occurred_at
             FROM hr_advance_month_item_lock_audit h
             LEFT JOIN tbl_users u ON u.id = h.acted_by
             LEFT JOIN tbl_contact c ON c.id = u.contact_id
             WHERE h.month_item_id = ?
             ORDER BY h.acted_at DESC, h.id DESC',
            [(int)$item['item_id']]
        );

        return [
            'payroll_period' => $item['payroll_period'],
            'advance_id' => (int)$item['advance_id'],
            'advance_ref' => $item['advance_ref'],
            'employee_id' => (int)$item['employee_id'],
            'employee_code' => $item['emp_code'],
            'employee_name' => $item['employee_name'],
            'item_id' => (int)$item['item_id'],
            'source_type' => $item['source_type'],
            'history' => $history,
        ];
    }

    public function updateMonthItem($period, $advanceId, array $data, $userId)
    {
        $period = $this->validPeriod($period);
        $advanceId = $this->positiveId($advanceId, 'advance_id');
        $employeeId = $this->employeeIdForAdvance($advanceId);
        return $this->withPayrollLocks([$employeeId], function () use ($period, $advanceId, $data, $userId, $employeeId) {
            $this->assertAdvanceOpen($employeeId, $period);
            return $this->updateMonthItemGuarded($period, $advanceId, $data, $userId);
        });
    }

    private function updateMonthItemGuarded($period, $advanceId, array $data, $userId)
    {
        $period = $this->validPeriod($period);
        $advanceId = $this->positiveId($advanceId, 'advance_id');
        $action = strtoupper(trim((string)($data['action'] ?? '')));
        $reason = $this->optionalText($data['reason'] ?? null, 500);
        $correctionReason = $this->optionalText($data['correction_reason'] ?? null, 500);
        $deductionCents = null;
        $correctionCents = 0;
        if (array_key_exists('correction_amount', $data) && $data['correction_amount'] !== '') {
            $correctionCents = $this->signedAmountToCents($data['correction_amount'], 'correction_amount');
        }

        if (!in_array($action, ['DEDUCT', 'SKIPPED', 'WAIVED', 'CORRECTION'], true)) {
            throw new InvalidArgumentException('action must be DEDUCT, SKIPPED, WAIVED, or CORRECTION.');
        }
        if (in_array($action, ['SKIPPED', 'WAIVED'], true) && $reason === null) {
            throw new InvalidArgumentException('A reason is required when an EMI is skipped or waived.');
        }
        if ($action === 'CORRECTION') {
            if ($correctionCents === 0 || $correctionReason === null) {
                throw new InvalidArgumentException('A non-zero correction and correction_reason are required.');
            }
            $deductionCents = 0;
        } elseif ($action === 'DEDUCT') {
            $deductionCents = array_key_exists('deduction_amount', $data)
                ? $this->amountToCents($data['deduction_amount'], 'deduction_amount')
                : null;
            if ($correctionCents !== 0 && $correctionReason === null) {
                throw new InvalidArgumentException('correction_reason is required for a correction amount.');
            }
        } else {
            $deductionCents = 0;
            $correctionCents = 0;
            $correctionReason = null;
        }
        if ($deductionCents < 0) {
            throw new InvalidArgumentException('deduction_amount cannot be negative.');
        }

        $inTransaction = false;
        try {
            $this->conn->beginTrans();
            $inTransaction = true;
            $month = $this->conn->runSingle(
                'SELECT id, status, source_type FROM hr_advance_month WHERE payroll_period = ? FOR UPDATE',
                [$period]
            );
            if (!$month) {
                throw new InvalidArgumentException('Create the monthly preview before editing an item.');
            }
            if ($month['source_type'] !== 'LIVE') {
                throw new InvalidArgumentException('Historical month items cannot be changed.');
            }
            $item = $this->conn->runSingle(
                'SELECT id, emi_amount, deduction_amount, action, status FROM hr_advance_month_item
                 WHERE advance_month_id = ? AND advance_id = ? FOR UPDATE',
                [$month['id'], $advanceId]
            );
            if (!$item) {
                throw new InvalidArgumentException('No EMI item exists for this advance and month.');
            }
            if ($item['status'] !== 'OPEN') {
                throw new AdvanceConflictException('A locked advance record cannot be edited. Unlock the individual record first.');
            }
            $balanceCents = $this->getBalanceCents($advanceId, $period);
            if ($action === 'DEDUCT' && $deductionCents === null) {
                $deductionCents = $item['action'] === 'DEDUCT'
                    ? $this->amountToCents($item['deduction_amount'], 'deduction_amount')
                    : min(
                        $this->amountToCents($item['emi_amount'], 'emi_amount'),
                        $balanceCents
                    );
            }
            if ($balanceCents - $deductionCents - $correctionCents < 0) {
                throw new InvalidArgumentException('The deduction and correction exceed the advance balance.');
            }
            $this->conn->runQuery(
                'UPDATE hr_advance_month_item
                 SET deduction_amount = ?, action = ?, reason = ?, correction_amount = ?, correction_reason = ?,
                     updated_by = ?
                 WHERE id = ?',
                [
                    $this->centsToAmount($deductionCents),
                    $action,
                    $reason,
                    $this->centsToAmount($correctionCents),
                    $correctionReason,
                    (int)$userId,
                    $item['id']
                ]
            );
            $this->conn->commitTrans();
            $inTransaction = false;
            return $this->getMonth($period);
        } catch (Exception $e) {
            if ($inTransaction) {
                $this->conn->rollbackTrans();
            }
            throw $e;
        }
    }

    public function lockMonth($period, $userId, array &$results = [])
    {
        $period = $this->validPeriod($period);
        return $this->withPayrollLocks($this->advanceCandidates($period, true), function ($guarded) use ($period, $userId, &$results) {
            return $this->lockMonthGuarded($period, $userId, $guarded, $results);
        });
    }

    private function lockMonthGuarded($period, $userId, array $guarded, array &$results)
    {
        $period = $this->validPeriod($period);
        $userId = $this->positiveId($userId, 'user_id');
        $inTransaction = false;
        try {
            $this->conn->beginTrans();
            $inTransaction = true;
            $month = $this->conn->runSingle(
                'SELECT * FROM hr_advance_month WHERE payroll_period = ? FOR UPDATE',
                [$period]
            );
            if (!$month) {
                throw new InvalidArgumentException('Create the monthly preview before locking it.');
            }
            if ($month['source_type'] !== 'LIVE') {
                throw new InvalidArgumentException('Historical months are already locked and cannot be changed.');
            }

            $expected = $this->conn->runQuery(
                'SELECT a.id, a.employee_id FROM hr_employee_advance a
                 JOIN hr_advance_emi_terms t ON t.advance_id = a.id
                 WHERE a.status = \'OPEN\' AND t.effective_from_period <= ?
                   AND (t.effective_to_period IS NULL OR t.effective_to_period >= ?)
                 ORDER BY a.id',
                [$period, $period]
            );
            foreach ($expected as $expectedRow) {
                $item = $this->conn->runSingle(
                    'SELECT id FROM hr_advance_month_item WHERE advance_month_id = ? AND advance_id = ?',
                    [$month['id'], $expectedRow['id']]
                );
                if (!$item && $this->getBalanceCents((int)$expectedRow['id'], $period) > 0) {
                    $employeeId = (int)$expectedRow['employee_id'];
                    $blocking = isset($guarded[$employeeId]) ? $this->blockingPayslipPeriod($employeeId, $period) : null;
                    if (!isset($guarded[$employeeId]) || $blocking !== null) {
                        $results[] = [
                            'employee_id' => $employeeId,
                            'advance_id' => (int)$expectedRow['id'],
                            'status' => 'skipped',
                            'reason' => $blocking !== null
                                ? 'Unlock the employee payslip for ' . $blocking . ' before changing advance.'
                                : 'Advance roster changed during the operation. Refresh and retry.',
                        ];
                        continue;
                    }
                    throw new InvalidArgumentException('A scheduled advance is missing from the month. Run the preview again.');
                }
            }

            $items = $this->conn->runQuery(
                'SELECT i.*, a.employee_id FROM hr_advance_month_item i
                 JOIN hr_employee_advance a ON a.id = i.advance_id
                 WHERE i.advance_month_id = ? ORDER BY i.advance_id FOR UPDATE',
                [$month['id']]
            );
            $eligible = [];
            foreach ($items as $item) {
                $employeeId = (int)$item['employee_id'];
                $blocking = isset($guarded[$employeeId]) ? $this->blockingPayslipPeriod($employeeId, $period) : null;
                if (!isset($guarded[$employeeId]) || $blocking !== null) {
                    $results[] = [
                        'employee_id' => $employeeId,
                        'advance_id' => (int)$item['advance_id'],
                        'status' => 'skipped',
                        'reason' => $blocking !== null
                            ? 'Unlock the employee payslip for ' . $blocking . ' before changing advance.'
                            : 'Advance roster changed during the operation. Refresh and retry.',
                    ];
                    continue;
                }
                $eligible[] = $item;
                $this->conn->runSingle('SELECT id FROM hr_employee_advance WHERE id = ? FOR UPDATE', [$item['advance_id']]);
                if (in_array($item['action'], ['SKIPPED', 'WAIVED'], true) && trim((string)$item['reason']) === '') {
                    throw new InvalidArgumentException('Every skipped or waived EMI must include a reason.');
                }
                if ((float)$item['correction_amount'] !== 0.0 && trim((string)$item['correction_reason']) === '') {
                    throw new InvalidArgumentException('Every correction must include a reason.');
                }
                $balanceCents = $this->getBalanceCents((int)$item['advance_id'], $period);
                $deductionCents = $this->amountToCents($item['deduction_amount'], 'deduction_amount');
                $correctionCents = $this->signedAmountToCents($item['correction_amount'], 'correction_amount');
                if ($item['status'] === 'LOCKED' && $month['status'] === 'LOCKED') {
                    $balanceCents += $deductionCents + $correctionCents;
                }
                if ($balanceCents - $deductionCents - $correctionCents < 0) {
                    throw new InvalidArgumentException('A monthly deduction exceeds its advance balance.');
                }
            }

            if ($month['status'] !== 'LOCKED' && !$results) {
                $this->conn->runQuery(
                    'UPDATE hr_advance_month SET status = \'LOCKED\', locked_by = ?, locked_at = NOW()
                     WHERE id = ?',
                    [$userId, $month['id']]
                );
                $this->conn->runQuery(
                    'INSERT INTO hr_advance_month_audit
                        (advance_month_id, action, old_status, new_status, acted_by)
                     VALUES (?, \'LOCK\', ?, \'LOCKED\', ?)',
                    [(int)$month['id'], $month['status'], $userId]
                );
            }
            foreach ($eligible as $item) {
                if ($item['status'] !== 'LOCKED') {
                    $this->conn->runQuery(
                        'UPDATE hr_advance_month_item
                         SET status = \'LOCKED\', locked_by = ?, locked_at = NOW(), updated_by = ?
                         WHERE id = ? AND status = \'OPEN\'',
                        [$userId, $userId, (int)$item['id']]
                    );
                    $this->recordItemLockAudit((int)$item['id'], 'LOCK', 'OPEN', 'LOCKED', null, $userId);
                    $results[] = ['employee_id' => (int)$item['employee_id'], 'advance_id' => (int)$item['advance_id'], 'status' => 'locked'];
                } else {
                    $results[] = ['employee_id' => (int)$item['employee_id'], 'advance_id' => (int)$item['advance_id'], 'status' => 'skipped', 'reason' => 'This advance record is already locked.'];
                }
                if ($this->getBalanceCents((int)$item['advance_id']) <= 0) {
                    $this->conn->runQuery(
                        'UPDATE hr_employee_advance SET status = \'CLOSED\', updated_by = ? WHERE id = ?',
                        [$userId, $item['advance_id']]
                    );
                }
            }
            $this->conn->commitTrans();
            $inTransaction = false;
            return $this->getMonth($period);
        } catch (Exception $e) {
            if ($inTransaction) {
                $this->conn->rollbackTrans();
            }
            throw $e;
        }
    }

    public function unlockMonth($period, $reason, $userId, array &$results = [])
    {
        $period = $this->validPeriod($period);
        return $this->withPayrollLocks($this->advanceCandidates($period, false), function ($guarded) use ($period, $reason, $userId, &$results) {
            return $this->unlockMonthGuarded($period, $reason, $userId, $guarded, $results);
        });
    }

    private function unlockMonthGuarded($period, $reason, $userId, array $guarded, array &$results)
    {
        $period = $this->validPeriod($period);
        $userId = $this->positiveId($userId, 'user_id');
        if (!is_string($reason)) {
            throw new InvalidArgumentException('reason must be a string.');
        }
        $reason = $this->requiredText($reason, 'reason', 1000);
        $inTransaction = false;
        try {
            $this->conn->beginTrans();
            $inTransaction = true;
            $month = $this->conn->runSingle(
                'SELECT * FROM hr_advance_month WHERE payroll_period = ? FOR UPDATE',
                [$period]
            );
            if (!$month) {
                throw new AdvanceNotFoundException('Advance month not found.');
            }
            if ($month['source_type'] !== 'LIVE') {
                throw new InvalidArgumentException('Historical imported months cannot be unlocked.');
            }
            $items = $this->conn->runQuery(
                'SELECT i.id, i.advance_id, i.status, a.employee_id
                 FROM hr_advance_month_item i
                 JOIN hr_employee_advance a ON a.id = i.advance_id
                 WHERE i.advance_month_id = ? ORDER BY i.advance_id FOR UPDATE',
                [(int)$month['id']]
            );
            $protected = false;
            foreach ($items as $item) {
                $employeeId = (int)$item['employee_id'];
                $blocking = isset($guarded[$employeeId]) ? $this->blockingPayslipPeriod($employeeId, $period) : null;
                if (!isset($guarded[$employeeId]) || $blocking !== null) {
                    $protected = true;
                    $results[] = [
                        'employee_id' => $employeeId,
                        'advance_id' => (int)$item['advance_id'],
                        'status' => 'skipped',
                        'reason' => $blocking !== null
                            ? 'Unlock the employee payslip for ' . $blocking . ' before changing advance.'
                            : 'Advance roster changed during the operation. Refresh and retry.',
                    ];
                    continue;
                }
                if ($item['status'] !== 'LOCKED') {
                    $results[] = ['employee_id' => $employeeId, 'advance_id' => (int)$item['advance_id'], 'status' => 'skipped', 'reason' => 'This advance record is already open.'];
                    continue;
                }
                $this->conn->runQuery(
                    'UPDATE hr_advance_month_item
                     SET status = \'OPEN\', locked_by = NULL, locked_at = NULL, updated_by = ?
                     WHERE id = ? AND status = \'LOCKED\'',
                    [$userId, (int)$item['id']]
                );
                $this->recordItemLockAudit((int)$item['id'], 'UNLOCK', 'LOCKED', 'OPEN', $reason, $userId);
                $results[] = ['employee_id' => $employeeId, 'advance_id' => (int)$item['advance_id'], 'status' => 'unlocked'];
                if ($this->getBalanceCents((int)$item['advance_id']) > 0) {
                    $this->conn->runQuery(
                        'UPDATE hr_employee_advance SET status = \'OPEN\', updated_by = ? WHERE id = ?',
                        [$userId, (int)$item['advance_id']]
                    );
                }
            }
            if ($month['status'] === 'LOCKED' && !$protected) {
                $this->conn->runQuery(
                    'UPDATE hr_advance_month
                     SET status = \'OPEN\', locked_by = NULL, locked_at = NULL
                     WHERE id = ?',
                    [(int)$month['id']]
                );
                $this->conn->runQuery(
                    'INSERT INTO hr_advance_month_audit
                        (advance_month_id, action, old_status, new_status, reason, acted_by)
                     VALUES (?, \'UNLOCK\', ?, \'OPEN\', ?, ?)',
                    [(int)$month['id'], $month['status'], $reason, $userId]
                );
            }
            $this->conn->commitTrans();
            $inTransaction = false;
            return $this->getMonth($period);
        } catch (Exception $e) {
            if ($inTransaction) {
                $this->conn->rollbackTrans();
            }
            throw $e;
        }
    }

    public function setMonthItemLock($period, $advanceId, $lock, $reason, $userId)
    {
        $period = $this->validPeriod($period);
        $advanceId = $this->positiveId($advanceId, 'advance_id');
        $employeeId = $this->employeeIdForAdvance($advanceId);
        return $this->withPayrollLocks([$employeeId], function () use ($period, $advanceId, $lock, $reason, $userId, $employeeId) {
            $this->assertAdvanceOpen($employeeId, $period);
            return $this->setMonthItemLockGuarded($period, $advanceId, $lock, $reason, $userId);
        });
    }

    private function setMonthItemLockGuarded($period, $advanceId, $lock, $reason, $userId)
    {
        $period = $this->validPeriod($period);
        $advanceId = $this->positiveId($advanceId, 'advance_id');
        $userId = $this->positiveId($userId, 'user_id');
        if (!is_bool($lock)) {
            throw new InvalidArgumentException('lock must be a boolean value.');
        }
        $reason = $this->optionalText($reason, 1000);
        if (!$lock && $reason === null) {
            throw new InvalidArgumentException('A reason is required to unlock an advance record.');
        }

        $inTransaction = false;
        try {
            $this->conn->beginTrans();
            $inTransaction = true;
            $month = $this->conn->runSingle(
                'SELECT id, status, source_type FROM hr_advance_month WHERE payroll_period = ? FOR UPDATE',
                [$period]
            );
            if (!$month) {
                throw new AdvanceNotFoundException('Advance month not found.');
            }
            if ($month['source_type'] !== 'LIVE') {
                throw new InvalidArgumentException('Historical imported records cannot be changed.');
            }
            $item = $this->conn->runSingle(
                'SELECT i.id, i.status, i.deduction_amount, i.correction_amount
                 FROM hr_advance_month_item i
                 WHERE i.advance_month_id = ? AND i.advance_id = ? FOR UPDATE',
                [(int)$month['id'], $advanceId]
            );
            if (!$item) {
                throw new AdvanceNotFoundException('No monthly item exists for this advance.');
            }
            if ($item['status'] === ($lock ? 'LOCKED' : 'OPEN')) {
                throw new AdvanceConflictException($lock
                    ? 'This advance record is already locked.'
                    : 'This advance record is already open.');
            }
            if ($lock) {
                $balanceCents = $this->getBalanceCents($advanceId, $period);
                $deductionCents = $this->amountToCents($item['deduction_amount'], 'deduction_amount');
                $correctionCents = $this->signedAmountToCents($item['correction_amount'], 'correction_amount');
                if ($balanceCents - $deductionCents - $correctionCents < 0) {
                    throw new InvalidArgumentException('The deduction and correction exceed the advance balance.');
                }
            }

            $oldStatus = $item['status'];
            $newStatus = $lock ? 'LOCKED' : 'OPEN';
            $this->conn->runQuery(
                'UPDATE hr_advance_month_item
                 SET status = ?, locked_by = ?, locked_at = ' . ($lock ? 'NOW()' : 'NULL') . ',
                     updated_by = ?
                 WHERE id = ?',
                [$newStatus, $lock ? $userId : null, $userId, (int)$item['id']]
            );
            $this->recordItemLockAudit(
                (int)$item['id'],
                $lock ? 'LOCK' : 'UNLOCK',
                $oldStatus,
                $newStatus,
                $reason,
                $userId
            );
            if ($this->getBalanceCents($advanceId) <= 0) {
                $this->conn->runQuery(
                    'UPDATE hr_employee_advance SET status = \'CLOSED\', updated_by = ? WHERE id = ?',
                    [$userId, $advanceId]
                );
            } else {
                $this->conn->runQuery(
                    'UPDATE hr_employee_advance SET status = \'OPEN\', updated_by = ? WHERE id = ?',
                    [$userId, $advanceId]
                );
            }
            $this->conn->commitTrans();
            $inTransaction = false;
            return $this->getMonth($period);
        } catch (Exception $e) {
            if ($inTransaction) {
                $this->conn->rollbackTrans();
            }
            throw $e;
        }
    }

    private function recordItemLockAudit($itemId, $action, $oldStatus, $newStatus, $reason, $userId)
    {
        $this->conn->runQuery(
            'INSERT INTO hr_advance_month_item_lock_audit
                (month_item_id, action, old_status, new_status, reason, acted_by)
             VALUES (?, ?, ?, ?, ?, ?)',
            [$itemId, $action, $oldStatus, $newStatus, $reason, $userId]
        );
    }

    public function recordPrincipalRepayment($advanceId, array $data, $userId)
    {
        $advanceId = $this->positiveId($advanceId, 'advance_id');
        $employeeId = $this->employeeIdForAdvance($advanceId);
        return $this->withPayrollLocks([$employeeId], function () use ($advanceId, $data, $userId, $employeeId) {
            return $this->recordPrincipalRepaymentGuarded($advanceId, $data, $userId, $employeeId);
        });
    }

    private function recordPrincipalRepaymentGuarded($advanceId, array $data, $userId, $employeeId)
    {
        $advanceId = $this->positiveId($advanceId, 'advance_id');
        $repaymentDate = $this->validDate($data['repayment_date'] ?? null, 'repayment_date');
        $amountCents = $this->amountToCents($data['amount'] ?? null, 'amount');
        $reason = $this->requiredText($data['reason'] ?? null, 'reason', 500);
        if ($amountCents <= 0) {
            throw new InvalidArgumentException('Repayment amount must be greater than zero.');
        }

        $inTransaction = false;
        try {
            $this->conn->beginTrans();
            $inTransaction = true;
            $advance = $this->conn->runSingle(
                'SELECT id, status, advance_date, tracking_start_period FROM hr_employee_advance WHERE id = ?',
                [$advanceId]
            );
            if (!$advance || $advance['status'] !== 'OPEN') {
                throw new InvalidArgumentException('Open advance not found.');
            }
            if ($repaymentDate < $advance['advance_date']) {
                throw new InvalidArgumentException('Repayment Date cannot be before the advance date.');
            }
            $period = $this->monthStart($repaymentDate);
            $latestLocked = $this->conn->runSingle(
                'SELECT MAX(payroll_period) AS payroll_period FROM hr_advance_month
                 WHERE status = \'LOCKED\' AND source_type = \'LIVE\' AND payroll_period >= ?',
                [$period]
            );
            if (!empty($latestLocked['payroll_period'])) {
                $period = date('Y-m-01', strtotime($latestLocked['payroll_period'] . ' +1 month'));
            }
            $month = $this->getOrCreateMonthForUpdate($period, $userId);
            while ($month['status'] === 'LOCKED') {
                $period = date('Y-m-01', strtotime($period . ' +1 month'));
                $month = $this->getOrCreateMonthForUpdate($period, $userId);
            }
            $this->assertAdvanceOpen($employeeId, $period);
            if ($period < $advance['tracking_start_period']) {
                throw new InvalidArgumentException('Repayment period precedes this advance tracking baseline.');
            }
            $advance = $this->conn->runSingle(
                'SELECT id, status, advance_date, tracking_start_period FROM hr_employee_advance WHERE id = ? FOR UPDATE',
                [$advanceId]
            );
            if (!$advance || $advance['status'] !== 'OPEN') {
                throw new InvalidArgumentException('Open advance not found.');
            }
            if ($repaymentDate < $advance['advance_date'] || $period < $advance['tracking_start_period']) {
                throw new InvalidArgumentException('Repayment Date or applied period precedes the advance tracking basis.');
            }
            $balanceCents = $this->getBalanceCents($advanceId, $period);
            if ($amountCents > $balanceCents) {
                throw new InvalidArgumentException('Repayment cannot exceed the current outstanding balance.');
            }
            $this->conn->runQuery(
                'INSERT INTO hr_advance_principal_repayment
                    (advance_id, repayment_date, amount, reason, applied_period, created_by)
                 VALUES (?, ?, ?, ?, ?, ?)',
                [
                    $advanceId,
                    $repaymentDate,
                    $this->centsToAmount($amountCents),
                    $reason,
                    $period,
                    (int)$userId
                ]
            );
            if ($amountCents === $balanceCents) {
                $this->conn->runQuery(
                    'UPDATE hr_employee_advance SET status = \'CLOSED\', updated_by = ? WHERE id = ?',
                    [(int)$userId, $advanceId]
                );
            }
            $this->conn->commitTrans();
            $inTransaction = false;
            return $this->getAdvanceDetails($advanceId);
        } catch (Exception $e) {
            if ($inTransaction) {
                $this->conn->rollbackTrans();
            }
            throw $e;
        }
    }

    public function getLockedDeductions($period, $employeeId)
    {
        $period = $this->validPeriod($period);
        $employeeId = $this->positiveId($employeeId, 'employee_id');
        $month = $this->conn->runSingle(
            'SELECT id, status, source_type FROM hr_advance_month WHERE payroll_period = ?',
            [$period]
        );
        if (!$month || $month['status'] !== 'LOCKED' || $month['source_type'] !== 'LIVE') {
            throw new AdvanceMonthNotLockedException('A live locked advance month is required for payslip deductions.');
        }
        $items = $this->conn->runQuery(
            'SELECT a.advance_ref, i.emi_amount, i.deduction_amount, i.action,
                    i.correction_amount, i.correction_reason
             FROM hr_advance_month_item i
             JOIN hr_employee_advance a ON a.id = i.advance_id
             WHERE i.advance_month_id = ? AND a.employee_id = ? AND i.status = \'LOCKED\'
             ORDER BY a.advance_ref',
            [$month['id'], $employeeId]
        );
        $deductionCents = 0;
        $correctionCents = 0;
        foreach ($items as &$item) {
            $deductionCents += $this->amountToCents($item['deduction_amount'], 'deduction_amount');
            $correctionCents += $this->signedAmountToCents($item['correction_amount'], 'correction_amount');
        }
        unset($item);
        return [
            'payroll_period' => $period,
            'employee_id' => $employeeId,
            'items' => $items,
            'deduction_amount' => $this->centsToAmount($deductionCents),
            'correction_amount' => $this->centsToAmount($correctionCents),
            'net_advance_deduction' => $this->centsToAmount($deductionCents + $correctionCents)
        ];
    }

    public function getFySummary($fyStartYear, array $filters = [])
    {
        $fyStartYear = $this->validateFyYear($fyStartYear);
        $start = sprintf('%04d-04-01', $fyStartYear);
        $end = sprintf('%04d-03-31', $fyStartYear + 1);
        $beforeStart = date('Y-m-d', strtotime($start . ' -1 day'));
        $filter = $this->buildEmployeeAdvanceFilters($filters);
        $advances = $this->conn->runQuery(
            'SELECT a.*, e.emp_code, e.old_emp_code, e.entity_id, ent.entity_name,
                    c.f_name, c.l_name, CONCAT(c.f_name, \' \', c.l_name) AS employee_name
             FROM hr_employee_advance a
             JOIN tbl_employee e ON e.id = a.employee_id
             JOIN tbl_contact c ON c.id = e.contact_id
             LEFT JOIN tbl_entity ent ON ent.id = e.entity_id
             WHERE a.advance_date <= ?' . $filter['sql'] .
                ' ORDER BY e.emp_code, a.advance_ref',
            array_merge([$end], $filter['params'])
        );
        foreach ($advances as &$advance) {
            $id = (int)$advance['id'];
            $isIssuedInFy = $advance['advance_date'] >= $start && $advance['advance_date'] <= $end;
            $openingCents = $isIssuedInFy ? 0 : $this->getBalanceCents($id, $beforeStart);
            $disbursedCents = $isIssuedInFy ? $this->amountToCents($advance['original_principal'], 'original_principal') : 0;
            $recoveries = $this->conn->runSingle(
                'SELECT COALESCE(SUM(i.deduction_amount + i.correction_amount), 0) AS total
                 FROM hr_advance_month_item i
                 JOIN hr_advance_month m ON m.id = i.advance_month_id
                 WHERE i.advance_id = ? AND m.status = \'LOCKED\' AND i.status = \'LOCKED\'
                   AND m.payroll_period BETWEEN ? AND ?',
                [$id, $start, $end]
            );
            $repayments = $this->conn->runSingle(
                'SELECT COALESCE(SUM(amount), 0) AS total FROM hr_advance_principal_repayment
                 WHERE advance_id = ? AND applied_period BETWEEN ? AND ?',
                [$id, $start, $end]
            );
            $recoveryCents = $this->signedAmountToCents($recoveries['total'], 'total');
            $repaymentCents = $this->amountToCents($repayments['total'], 'total');
            $closingCents = $openingCents + $disbursedCents - $recoveryCents - $repaymentCents;
            $advance['fy_start_year'] = $fyStartYear;
            $advance['opening_balance'] = $this->centsToAmount($openingCents);
            $advance['disbursed'] = $this->centsToAmount($disbursedCents);
            $advance['emi_recoveries'] = $this->centsToAmount($recoveryCents);
            $advance['principal_repayments'] = $this->centsToAmount($repaymentCents);
            $advance['closing_balance'] = $this->centsToAmount($closingCents);
        }
        unset($advance);
        return $advances;
    }

    public function importAnnualRows(array $rows, $fyStartYear, array $repaymentsByRef, $userId, $filename, $dryRun = false)
    {
        $fyStartYear = $this->validateFyYear($fyStartYear);
        $start = sprintf('%04d-04-01', $fyStartYear);
        $end = sprintf('%04d-03-31', $fyStartYear + 1);
        $normalizedRows = [];
        $errors = [];
        $seenRefs = [];
        $monthColumns = [
            4 => 'apr_recovery',
            5 => 'may_recovery',
            6 => 'jun_recovery',
            7 => 'jul_recovery',
            8 => 'aug_recovery',
            9 => 'sep_recovery',
            10 => 'oct_recovery',
            11 => 'nov_recovery',
            12 => 'dec_recovery',
            1 => 'jan_recovery',
            2 => 'feb_recovery',
            3 => 'mar_recovery'
        ];

        foreach ($rows as $index => $row) {
            $rowNumber = (int)($row['_excel_row'] ?? ($index + 2));
            $ref = trim((string)($row['advance_ref'] ?? ''));
            try {
                if ($ref === '' || strlen($ref) > 64) {
                    throw new InvalidArgumentException('Advance Ref is required and must be 64 characters or fewer.');
                }
                if (isset($seenRefs[strtoupper($ref)])) {
                    throw new InvalidArgumentException('Advance Ref appears more than once in this FY workbook.');
                }
                $seenRefs[strtoupper($ref)] = true;
                $employeeCode = $this->requiredText($row['employee_code'] ?? null, 'Employee Code', 64);
                $advanceDate = $this->validDate($row['advance_date'] ?? null, 'Advance Date');
                if ($advanceDate > $end) {
                    throw new InvalidArgumentException('Advance Date cannot be after the selected financial year.');
                }
                $principal = $this->amountToCents($row['original_principal'] ?? null, 'Original Principal');
                $opening = $this->amountToCents($row['opening_balance'] ?? null, 'Opening Balance');
                $emi = $this->amountToCents($row['monthly_emi'] ?? null, 'Monthly EMI');
                $closing = $this->amountToCents($row['closing_balance'] ?? null, 'Closing Balance');
                if ($principal <= 0 || $emi <= 0) {
                    throw new InvalidArgumentException('Original Principal and Monthly EMI must be greater than zero.');
                }
                $isNewThisFy = $advanceDate >= $start;
                if ($isNewThisFy && $opening !== 0) {
                    throw new InvalidArgumentException('Opening Balance must be zero for an advance issued in the selected FY.');
                }
                $recoveries = [];
                $recoveryTotal = 0;
                foreach ($monthColumns as $month => $column) {
                    $value = $row[$column] ?? null;
                    if ($value === null || trim((string)$value) === '') {
                        $recoveries[$month] = null;
                        continue;
                    }
                    $recovery = $this->amountToCents($value, strtoupper($column));
                    $monthDate = sprintf('%04d-%02d-01', $fyStartYear + ($month < 4 ? 1 : 0), $month);
                    if ($advanceDate > date('Y-m-t', strtotime($monthDate)) && $recovery !== 0) {
                        throw new InvalidArgumentException('A recovery cannot be recorded before the advance date.');
                    }
                    $recoveries[$month] = $recovery;
                    $recoveryTotal += $recovery;
                }
                if (!$isNewThisFy && $opening > $principal) {
                    throw new InvalidArgumentException('Opening Balance cannot exceed Original Principal.');
                }
                $principalRepayments = (int)($repaymentsByRef[strtoupper($ref)] ?? 0);
                $expectedClosing = $opening + ($isNewThisFy ? $principal : 0) - $recoveryTotal - $principalRepayments;
                if ($expectedClosing < 0 || $expectedClosing !== $closing) {
                    throw new InvalidArgumentException(
                        'Closing Balance does not reconcile; expected ' . $this->centsToAmount($expectedClosing) .
                        ' after monthly recoveries and the Principal Repayments sheet.'
                    );
                }
                $normalizedRows[] = [
                    'row_number' => $rowNumber,
                    'advance_ref' => $ref,
                    'employee_code' => $employeeCode,
                    'advance_date' => $advanceDate,
                    'original_principal' => $principal,
                    'opening_balance' => $opening,
                    'monthly_emi' => $emi,
                    'recoveries' => $recoveries,
                    'closing_balance' => $closing,
                    'issued_this_fy' => $isNewThisFy
                ];
            } catch (Exception $e) {
                $errors[] = ['row_number' => $rowNumber, 'advance_ref' => $ref, 'error' => $e->getMessage()];
            }
        }
        if ($errors) {
            throw new AdvanceImportValidationException($errors);
        }

        $employeeIds = [];
        foreach ($normalizedRows as &$row) {
            try {
                $row['employee_id'] = $this->resolveEmployeeIdByCode($row['employee_code']);
                $employeeIds[$row['employee_id']] = true;
            } catch (Exception $e) {
                $errors[] = ['row_number' => $row['row_number'], 'advance_ref' => $row['advance_ref'], 'error' => $e->getMessage()];
            }
        }
        unset($row);
        if ($errors) {
            throw new AdvanceImportValidationException($errors);
        }

        $locks = [];
        $payrollLocks = [];
        $inTransaction = false;
        try {
            $ids = array_keys($employeeIds);
            sort($ids, SORT_NUMERIC);
            foreach ($ids as $employeeId) {
                $payrollLocks[] = PayrollInputGuard::acquireEmployeeLock($this->conn, (int)$employeeId);
            }
            foreach ($ids as $employeeId) {
                $this->assertAdvanceOpen((int)$employeeId, $start);
                $locks[] = self::acquireEmployeeOperationLock($this->conn, $employeeId);
            }
            $this->conn->beginTrans();
            $inTransaction = true;

            if ($this->importExists('ANNUAL', $fyStartYear)) {
                    throw new AdvanceConflictException('An Annual Import for this financial year has already been committed.');
            }
            $occupiedMonths = $this->conn->runSingle(
                'SELECT payroll_period FROM hr_advance_month WHERE payroll_period BETWEEN ? AND ? LIMIT 1 FOR UPDATE',
                [$start, $end]
            );
            if ($occupiedMonths) {
                throw new AdvanceConflictException('One or more months in this FY already have advance records and cannot be imported again.');
            }

            foreach ($normalizedRows as &$row) {
                if ($row['employee_id'] !== $this->resolveEmployeeIdByCode($row['employee_code'])) {
                    throw new AdvanceConflictException('Employee mapping changed during import; retry the request.');
                }
                $existing = $this->conn->runSingle(
                    'SELECT * FROM hr_employee_advance WHERE advance_ref = ? FOR UPDATE',
                    [$row['advance_ref']]
                );
                if ($existing) {
                    if ((int)$existing['employee_id'] !== (int)$row['employee_id']
                        || $existing['advance_date'] !== $row['advance_date']
                        || $this->amountToCents($existing['original_principal'], 'Original Principal') !== $row['original_principal']) {
                        $errors[] = [
                            'row_number' => $row['row_number'],
                            'advance_ref' => $row['advance_ref'],
                            'error' => 'Advance Ref already belongs to a different employee or has different original details.'
                        ];
                        continue;
                    }
                    if ($existing['tracking_start_period'] > $start) {
                        $errors[] = [
                            'row_number' => $row['row_number'],
                            'advance_ref' => $row['advance_ref'],
                            'error' => 'This FY precedes the existing tracking baseline; import the earliest FY first.'
                        ];
                        continue;
                    }
                    $priorBalance = $this->getBalanceCents((int)$existing['id'], date('Y-m-d', strtotime($start . ' -1 day')));
                    if (!$row['issued_this_fy'] && $priorBalance !== $row['opening_balance']) {
                        $errors[] = [
                            'row_number' => $row['row_number'],
                            'advance_ref' => $row['advance_ref'],
                            'error' => 'Opening Balance does not match the previous FY closing balance.'
                        ];
                        continue;
                    }
                    $row['advance_id'] = (int)$existing['id'];
                } else {
                    $trackingStart = $row['issued_this_fy']
                        ? $this->monthStart($row['advance_date'])
                        : $start;
                    $trackingOpening = $row['issued_this_fy']
                        ? $row['original_principal']
                        : $row['opening_balance'];
                    $this->conn->runQuery(
                        'INSERT INTO hr_employee_advance
                            (advance_ref, employee_id, advance_date, original_principal, tracking_start_period,
                             tracking_opening_balance, status, created_by)
                         VALUES (?, ?, ?, ?, ?, ?, \'OPEN\', ?)',
                        [
                            $row['advance_ref'],
                            $row['employee_id'],
                            $row['advance_date'],
                            $this->centsToAmount($row['original_principal']),
                            $trackingStart,
                            $this->centsToAmount($trackingOpening),
                            (int)$userId
                        ]
                    );
                    $row['advance_id'] = (int)$this->conn->runSingle('SELECT LAST_INSERT_ID() AS id')['id'];
                }
            }
            unset($row);
            if ($errors) {
                throw new AdvanceImportValidationException($errors);
            }

            $this->conn->runQuery(
                'INSERT INTO hr_advance_import_batch
                    (import_type, fy_start_year, uploaded_filename, status, row_count, imported_count, created_by)
                 VALUES (\'ANNUAL\', ?, ?, \'IMPORTED\', ?, ?, ?)',
                [$fyStartYear, basename((string)$filename), count($normalizedRows), count($normalizedRows), (int)$userId]
            );
            $batchId = (int)$this->conn->runSingle('SELECT LAST_INSERT_ID() AS id')['id'];

            $periods = [];
            for ($offset = 0; $offset < 12; $offset++) {
                $period = date('Y-m-01', strtotime($start . ' +' . $offset . ' months'));
                $periods[] = $period;
                $this->conn->runQuery(
                    'INSERT INTO hr_advance_month
                        (payroll_period, status, source_type, import_batch_id, locked_by, locked_at, created_by)
                     VALUES (?, \'LOCKED\', \'HISTORICAL_IMPORT\', ?, ?, NOW(), ?)',
                    [$period, $batchId, (int)$userId, (int)$userId]
                );
                $monthId = (int)$this->conn->runSingle('SELECT LAST_INSERT_ID() AS id')['id'];
                foreach ($normalizedRows as $row) {
                    $monthNumber = (int)date('n', strtotime($period));
                    if ($row['recoveries'][$monthNumber] === null) {
                        continue;
                    }
                    $this->conn->runQuery(
                        'INSERT INTO hr_advance_month_item
                            (advance_month_id, advance_id, emi_amount, deduction_amount,
                             status, locked_by, locked_at, action, created_by, updated_by)
                         VALUES (?, ?, ?, ?, \'LOCKED\', ?, NOW(), \'HISTORICAL\', ?, ?)',
                        [
                            $monthId,
                            $row['advance_id'],
                            $this->centsToAmount($row['monthly_emi']),
                            $this->centsToAmount($row['recoveries'][$monthNumber]),
                            (int)$userId,
                            (int)$userId,
                            (int)$userId,
                        ]
                    );
                }
            }

            foreach ($normalizedRows as $row) {
                $this->ensureImportedEmiTerm(
                    $row['advance_id'],
                    $row['issued_this_fy'] ? $this->monthStart($row['advance_date']) : $start,
                    $row['monthly_emi'],
                    $userId
                );
                $balance = $this->getBalanceCents($row['advance_id']);
                if ($balance <= 0) {
                    $this->conn->runQuery(
                        'UPDATE hr_employee_advance SET status = \'CLOSED\', updated_by = ? WHERE id = ?',
                        [(int)$userId, $row['advance_id']]
                    );
                }
            }

            $rowReport = array_map(function ($row) {
                return [
                    'row_number' => $row['row_number'],
                    'advance_ref' => $row['advance_ref'],
                    'outcome' => 'VALIDATED'
                ];
            }, $normalizedRows);
            if ($dryRun) {
                $this->conn->rollbackTrans();
                $inTransaction = false;
                return [
                    'preview' => true,
                    'fy_start_year' => $fyStartYear,
                    'would_import_rows' => count($normalizedRows),
                    'historical_periods' => $periods,
                    'rows' => $rowReport,
                    'message' => 'Annual advance import preview passed; no data was committed.'
                ];
            }
            $this->conn->commitTrans();
            $inTransaction = false;
            return [
                'import_batch_id' => $batchId,
                'fy_start_year' => $fyStartYear,
                'imported_rows' => count($normalizedRows),
                'historical_periods' => $periods,
                'rows' => $rowReport,
                'message' => 'Annual advance data imported successfully.'
            ];
        } catch (Exception $e) {
            if ($inTransaction) {
                $this->conn->rollbackTrans();
            }
            throw $e;
        } finally {
            foreach (array_reverse($locks) as $lockName) {
                self::releaseEmployeeOperationLock($this->conn, $lockName);
            }
            foreach (array_reverse($payrollLocks) as $lockName) {
                PayrollInputGuard::releaseEmployeeLock($this->conn, $lockName);
            }
        }
    }

    public function importPrincipalRepaymentRows(array $rows, $fyStartYear, $userId, $filename, $dryRun = false)
    {
        $fyStartYear = $this->validateFyYear($fyStartYear);
        $start = sprintf('%04d-04-01', $fyStartYear);
        $end = sprintf('%04d-03-31', $fyStartYear + 1);
        $normalizedRows = [];
        $errors = [];
        foreach ($rows as $index => $row) {
            $rowNumber = (int)($row['_excel_row'] ?? ($index + 2));
            $ref = trim((string)($row['advance_ref'] ?? ''));
            try {
                if ($ref === '' || strlen($ref) > 64) {
                    throw new InvalidArgumentException('Advance Ref is required and must be 64 characters or fewer.');
                }
                $employeeCode = $this->requiredText($row['employee_code'] ?? null, 'Employee Code', 64);
                $repaymentDate = $this->validDate($row['repayment_date'] ?? null, 'Repayment Date');
                if ($repaymentDate < $start || $repaymentDate > $end) {
                    throw new InvalidArgumentException('Repayment Date must fall within the selected financial year.');
                }
                $amount = $this->amountToCents($row['amount'] ?? null, 'Amount');
                if ($amount <= 0) {
                    throw new InvalidArgumentException('Repayment Amount must be greater than zero.');
                }
                $reason = $this->requiredText($row['reason'] ?? null, 'Reason', 500);
                $normalizedRows[] = [
                    'row_number' => $rowNumber,
                    'advance_ref' => $ref,
                    'employee_code' => $employeeCode,
                    'repayment_date' => $repaymentDate,
                    'amount' => $amount,
                    'reason' => $reason
                ];
            } catch (Exception $e) {
                $errors[] = ['row_number' => $rowNumber, 'advance_ref' => $ref, 'error' => $e->getMessage()];
            }
        }
        if ($errors) {
            throw new AdvanceImportValidationException($errors);
        }

        $employeeIds = [];
        foreach ($normalizedRows as &$row) {
            $row['employee_id'] = $this->resolveEmployeeIdByCode($row['employee_code']);
            $employeeIds[$row['employee_id']] = true;
        }
        unset($row);
        $ids = array_keys($employeeIds);
        sort($ids, SORT_NUMERIC);
        $payrollLocks = [];
        $inTransaction = false;
        try {
            foreach ($ids as $employeeId) {
                $payrollLocks[] = PayrollInputGuard::acquireEmployeeLock($this->conn, (int)$employeeId);
            }
            foreach ($normalizedRows as $row) {
                $this->assertAdvanceOpen($row['employee_id'], $this->monthStart($row['repayment_date']));
            }
            $this->conn->beginTrans();
            $inTransaction = true;
            if ($this->importExists('PRINCIPAL_REPAYMENT', $fyStartYear)) {
                throw new AdvanceConflictException('A Principal Repayments import for this financial year has already been committed.');
            }
            if (!$this->importExists('ANNUAL', $fyStartYear)) {
                throw new AdvanceConflictException('Import the Annual Import for this financial year before principal repayments.');
            }
            usort($normalizedRows, function ($left, $right) {
                return [$left['repayment_date'], $left['advance_ref'], $left['row_number']]
                    <=> [$right['repayment_date'], $right['advance_ref'], $right['row_number']];
            });
            $seen = [];
            $importedRepaymentsByAdvance = [];
            foreach ($normalizedRows as &$row) {
                $employeeId = $this->resolveEmployeeIdByCode($row['employee_code']);
                if ($employeeId !== $row['employee_id']) {
                    throw new AdvanceConflictException('Employee mapping changed during import; retry the request.');
                }
                $advance = $this->conn->runSingle(
                    'SELECT * FROM hr_employee_advance WHERE advance_ref = ? FOR UPDATE',
                    [$row['advance_ref']]
                );
                if (!$advance || (int)$advance['employee_id'] !== $employeeId) {
                    $errors[] = [
                        'row_number' => $row['row_number'],
                        'advance_ref' => $row['advance_ref'],
                        'error' => 'Advance Ref was not found for the supplied Employee Code; import the Annual Import first.'
                    ];
                    continue;
                }
                $row['advance_id'] = (int)$advance['id'];
                $duplicateKey = $row['advance_id'] . '|' . $row['repayment_date'] . '|' . $row['amount'];
                if (isset($seen[$duplicateKey])) {
                    $errors[] = [
                        'row_number' => $row['row_number'],
                        'advance_ref' => $row['advance_ref'],
                        'error' => 'This repayment is duplicated in the workbook.'
                    ];
                    continue;
                }
                $seen[$duplicateKey] = true;
                $existing = $this->conn->runSingle(
                    'SELECT id FROM hr_advance_principal_repayment
                     WHERE advance_id = ? AND repayment_date = ? AND amount = ? AND reason = ?',
                    [
                        $row['advance_id'],
                        $row['repayment_date'],
                        $this->centsToAmount($row['amount']),
                        $row['reason']
                    ]
                );
                if ($existing) {
                    $errors[] = [
                        'row_number' => $row['row_number'],
                        'advance_ref' => $row['advance_ref'],
                        'error' => 'An identical principal repayment already exists.'
                    ];
                    continue;
                }
                $period = $this->monthStart($row['repayment_date']);
                $row['applied_period'] = $period;
                if ($period < $advance['tracking_start_period']) {
                    $errors[] = [
                        'row_number' => $row['row_number'],
                        'advance_ref' => $row['advance_ref'],
                        'error' => 'Repayment Date precedes this advance tracking baseline.'
                    ];
                    continue;
                }
                if ($row['repayment_date'] < $advance['advance_date']) {
                    $errors[] = [
                        'row_number' => $row['row_number'],
                        'advance_ref' => $row['advance_ref'],
                        'error' => 'Repayment Date cannot be before the advance date.'
                    ];
                    continue;
                }
                $alreadyImported = 0;
                foreach ($importedRepaymentsByAdvance[$row['advance_id']] ?? [] as $priorRepayment) {
                    if ($priorRepayment['period'] <= $period) {
                        $alreadyImported += $priorRepayment['amount'];
                    }
                }
                $availableBalance = $this->getBalanceCents($row['advance_id'], $period) - $alreadyImported;
                if ($row['amount'] > $availableBalance) {
                    $errors[] = [
                        'row_number' => $row['row_number'],
                        'advance_ref' => $row['advance_ref'],
                        'error' => 'Repayment Amount exceeds the outstanding balance for that period.'
                    ];
                    continue;
                }
                $importedRepaymentsByAdvance[$row['advance_id']][] = [
                    'period' => $period,
                    'amount' => $row['amount']
                ];
            }
            unset($row);
            if ($errors) {
                throw new AdvanceImportValidationException($errors);
            }

            $this->conn->runQuery(
                'INSERT INTO hr_advance_import_batch
                    (import_type, fy_start_year, uploaded_filename, status, row_count, imported_count, created_by)
                 VALUES (\'PRINCIPAL_REPAYMENT\', ?, ?, \'IMPORTED\', ?, ?, ?)',
                [$fyStartYear, basename((string)$filename), count($normalizedRows), count($normalizedRows), (int)$userId]
            );
            $batchId = (int)$this->conn->runSingle('SELECT LAST_INSERT_ID() AS id')['id'];
            $affectedAdvances = [];
            foreach ($normalizedRows as $row) {
                $this->conn->runQuery(
                    'INSERT INTO hr_advance_principal_repayment
                        (advance_id, repayment_date, amount, reason, applied_period, import_batch_id, created_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?)',
                    [
                        $row['advance_id'],
                        $row['repayment_date'],
                        $this->centsToAmount($row['amount']),
                        $row['reason'],
                        $row['applied_period'],
                        $batchId,
                        (int)$userId
                    ]
                );
                $affectedAdvances[$row['advance_id']] = true;
            }
            foreach (array_keys($affectedAdvances) as $advanceId) {
                if ($this->getBalanceCents((int)$advanceId) <= 0) {
                    $this->conn->runQuery(
                        'UPDATE hr_employee_advance SET status = \'CLOSED\', updated_by = ? WHERE id = ?',
                        [(int)$userId, (int)$advanceId]
                    );
                }
            }
            $rowReport = array_map(function ($row) {
                return [
                    'row_number' => $row['row_number'],
                    'advance_ref' => $row['advance_ref'],
                    'outcome' => 'VALIDATED'
                ];
            }, $normalizedRows);
            if ($dryRun) {
                $this->conn->rollbackTrans();
                $inTransaction = false;
                return [
                    'preview' => true,
                    'fy_start_year' => $fyStartYear,
                    'would_import_rows' => count($normalizedRows),
                    'rows' => $rowReport,
                    'message' => 'Principal repayment import preview passed; no data was committed.'
                ];
            }
            $this->conn->commitTrans();
            $inTransaction = false;
            return [
                'import_batch_id' => $batchId,
                'fy_start_year' => $fyStartYear,
                'imported_rows' => count($normalizedRows),
                'rows' => $rowReport,
                'message' => 'Principal repayments imported successfully.'
            ];
        } catch (Exception $e) {
            if ($inTransaction) {
                $this->conn->rollbackTrans();
            }
            throw $e;
        } finally {
            foreach (array_reverse($payrollLocks) as $lockName) {
                PayrollInputGuard::releaseEmployeeLock($this->conn, $lockName);
            }
        }
    }

    private function importExists($type, $fyStartYear)
    {
        return (bool)$this->conn->runSingle(
            'SELECT id FROM hr_advance_import_batch
             WHERE import_type = ? AND fy_start_year = ? AND status = \'IMPORTED\' LIMIT 1',
            [$type, $fyStartYear]
        );
    }

    private function resolveEmployeeIdByCode($employeeCode)
    {
        $rows = $this->conn->runQuery(
            'SELECT id FROM tbl_employee WHERE emp_code = ? OR old_emp_code = ?',
            [$employeeCode, $employeeCode]
        );
        if (count($rows) !== 1) {
            throw new InvalidArgumentException(
                count($rows) === 0
                    ? 'Employee Code was not found.'
                    : 'Employee Code matches more than one employee.'
            );
        }
        return (int)$rows[0]['id'];
    }

    private function ensureImportedEmiTerm($advanceId, $period, $emiCents, $userId)
    {
        $sameStart = $this->conn->runSingle(
            'SELECT id, monthly_emi FROM hr_advance_emi_terms
             WHERE advance_id = ? AND effective_from_period = ? FOR UPDATE',
            [$advanceId, $period]
        );
        if ($sameStart) {
            if ($this->amountToCents($sameStart['monthly_emi'], 'monthly_emi') !== $emiCents) {
                throw new InvalidArgumentException('Existing EMI term conflicts with the annual import.');
            }
            return;
        }
        $future = $this->conn->runSingle(
            'SELECT id FROM hr_advance_emi_terms
             WHERE advance_id = ? AND effective_from_period > ? LIMIT 1 FOR UPDATE',
            [$advanceId, $period]
        );
        if ($future) {
            throw new InvalidArgumentException('Import financial years chronologically for an advance with later EMI terms.');
        }
        $prior = $this->conn->runSingle(
            'SELECT id, monthly_emi FROM hr_advance_emi_terms
             WHERE advance_id = ? AND effective_from_period < ?
             ORDER BY effective_from_period DESC LIMIT 1 FOR UPDATE',
            [$advanceId, $period]
        );
        if ($prior && $this->amountToCents($prior['monthly_emi'], 'monthly_emi') === $emiCents) {
            return;
        }
        if ($prior) {
            $this->conn->runQuery(
                'UPDATE hr_advance_emi_terms SET effective_to_period = DATE_SUB(?, INTERVAL 1 DAY)
                 WHERE id = ?',
                [$period, $prior['id']]
            );
        }
        $this->conn->runQuery(
            'INSERT INTO hr_advance_emi_terms
                (advance_id, monthly_emi, effective_from_period, reason, created_by)
             VALUES (?, ?, ?, ?, ?)',
            [$advanceId, $this->centsToAmount($emiCents), $period, 'Historical FY import', (int)$userId]
        );
    }

    private function validateFyYear($value)
    {
        if (!is_string($value) && !is_int($value)) {
            throw new InvalidArgumentException('fy_start_year must be between 2000 and 2100.');
        }
        $raw = trim((string)$value);
        if (!preg_match('/^\d{4}$/', $raw) || (int)$raw < 2000 || (int)$raw > 2100) {
            throw new InvalidArgumentException('fy_start_year must be between 2000 and 2100.');
        }
        return (int)$raw;
    }

    private function getBalanceCents($advanceId, $throughPeriod = null)
    {
        $params = [];
        $periodClause = '';
        if ($throughPeriod !== null) {
            $periodClause = ' AND m.payroll_period <= ?';
        }
        $repaymentPeriodClause = '';
        if ($throughPeriod !== null) {
            $repaymentPeriodClause = ' AND r.applied_period <= ?';
        }
        $query = 'SELECT a.tracking_opening_balance,
                    COALESCE((SELECT SUM(i.deduction_amount + i.correction_amount)
                              FROM hr_advance_month_item i
                              JOIN hr_advance_month m ON m.id = i.advance_month_id
                              WHERE i.advance_id = a.id AND m.status = \'LOCKED\'
                                AND i.status = \'LOCKED\'
                                AND m.payroll_period >= a.tracking_start_period' . $periodClause . '), 0) AS recoveries,
                    COALESCE((SELECT SUM(r.amount) FROM hr_advance_principal_repayment r
                              WHERE r.advance_id = a.id
                                AND r.applied_period >= a.tracking_start_period' . $repaymentPeriodClause . '), 0) AS repayments
                 FROM hr_employee_advance a WHERE a.id = ?';
        if ($throughPeriod !== null) {
            $params[] = $throughPeriod;
            $params[] = $throughPeriod;
        }
        $params[] = $advanceId;
        $row = $this->conn->runSingle($query, $params);
        if (!$row) {
            throw new InvalidArgumentException('Advance not found.');
        }
        return $this->amountToCents($row['tracking_opening_balance'], 'tracking_opening_balance')
            - $this->signedAmountToCents($row['recoveries'], 'recoveries')
            - $this->amountToCents($row['repayments'], 'repayments');
    }

    private function getEffectiveEmi($advanceId, $period)
    {
        $term = $this->getTermRow($advanceId, $period);
        return $term ? $term['monthly_emi'] : null;
    }

    private function getTermRow($advanceId, $period)
    {
        return $this->conn->runSingle(
            'SELECT id, monthly_emi, effective_from_period, effective_to_period
             FROM hr_advance_emi_terms
             WHERE advance_id = ? AND effective_from_period <= ?
               AND (effective_to_period IS NULL OR effective_to_period >= ?)
             ORDER BY effective_from_period DESC LIMIT 1',
            [$advanceId, $period, $period]
        );
    }

    private function positiveId($value, $name)
    {
        if (!is_string($value) && !is_int($value)) {
            throw new InvalidArgumentException($name . ' must be a positive integer.');
        }
        $raw = trim((string)$value);
        if ($raw === '' || !ctype_digit($raw) || (int)$raw <= 0) {
            throw new InvalidArgumentException($name . ' must be a positive integer.');
        }
        return (int)$raw;
    }

    private function optionalFilterText($value, $name)
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value) && !is_int($value)) {
            throw new InvalidArgumentException($name . ' must be a string.');
        }
        $value = trim((string)$value);
        if ($value === '') {
            return null;
        }
        if (strlen($value) > 100) {
            throw new InvalidArgumentException($name . ' cannot exceed 100 characters.');
        }
        return $value;
    }

    private function buildEmployeeAdvanceFilters(array $filters)
    {
        $conditions = [];
        $params = [];

        $employeeId = $this->optionalFilterId($filters['employee_id'] ?? null, 'employee_id');
        if ($employeeId !== null) {
            $conditions[] = 'a.employee_id = ?';
            $params[] = $employeeId;
        }
        $entityId = $this->optionalFilterId($filters['entity_id'] ?? null, 'entity_id');
        if ($entityId !== null) {
            $conditions[] = 'e.entity_id = ?';
            $params[] = $entityId;
        }

        $search = $this->optionalFilterText($filters['search'] ?? null, 'search');
        if ($search !== null) {
            $like = '%' . $search . '%';
            $searchConditions = [
                'e.emp_code LIKE ?',
                'e.old_emp_code LIKE ?',
                'c.f_name LIKE ?',
                'c.l_name LIKE ?',
                'CONCAT(c.f_name, \' \', c.l_name) LIKE ?'
            ];
            array_push($params, $like, $like, $like, $like, $like);
            if (ctype_digit($search)) {
                $searchConditions[] = 'e.id = ?';
                $params[] = (int)$search;
            }
            $conditions[] = '(' . implode(' OR ', $searchConditions) . ')';
        }

        $employeeName = $this->optionalFilterText($filters['employee_name'] ?? null, 'employee_name');
        if ($employeeName !== null) {
            $like = '%' . $employeeName . '%';
            $conditions[] = '(c.f_name LIKE ? OR c.l_name LIKE ? OR CONCAT(c.f_name, \' \', c.l_name) LIKE ?)';
            array_push($params, $like, $like, $like);
        }

        return [
            'sql' => $conditions ? ' AND ' . implode(' AND ', $conditions) : '',
            'params' => $params
        ];
    }

    private function optionalFilterId($value, $name)
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value) && !is_int($value)) {
            throw new InvalidArgumentException($name . ' must be a positive integer.');
        }
        if (trim((string)$value) === '') {
            return null;
        }
        return $this->positiveId($value, $name);
    }

    private function validDate($value, $name)
    {
        $date = is_string($value) ? trim($value) : '';
        $parsed = DateTime::createFromFormat('!Y-m-d', $date);
        $errors = DateTime::getLastErrors();
        if (!$parsed || ($errors && ($errors['warning_count'] || $errors['error_count'])) || $parsed->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException($name . ' must be a valid YYYY-MM-DD date.');
        }
        return $date;
    }

    private function validPeriod($value)
    {
        $period = $this->validDate($value, 'payroll_period');
        if (substr($period, 8, 2) !== '01') {
            throw new InvalidArgumentException('payroll_period must be the first day of a month (YYYY-MM-01).');
        }
        return $period;
    }

    private function monthStart($date)
    {
        return substr($date, 0, 7) . '-01';
    }

    private function amountToCents($value, $name)
    {
        if (!is_string($value) && !is_numeric($value)) {
            throw new InvalidArgumentException($name . ' must be a valid amount.');
        }
        $raw = trim((string)$value);
        if (!preg_match('/^\d+(?:\.\d{1,2})?$/', $raw)) {
            throw new InvalidArgumentException($name . ' must be a non-negative amount with at most two decimal places.');
        }
        $parts = explode('.', $raw, 2);
        return ((int)$parts[0] * 100) + (int)str_pad($parts[1] ?? '0', 2, '0');
    }

    private function signedAmountToCents($value, $name)
    {
        if (!is_string($value) && !is_numeric($value)) {
            throw new InvalidArgumentException($name . ' must be a valid amount.');
        }
        $raw = trim((string)$value);
        if (!preg_match('/^-?\d+(?:\.\d{1,2})?$/', $raw)) {
            throw new InvalidArgumentException($name . ' must be an amount with at most two decimal places.');
        }
        $negative = substr($raw, 0, 1) === '-';
        $cents = $this->amountToCents($negative ? substr($raw, 1) : $raw, $name);
        return $negative ? -$cents : $cents;
    }

    private function centsToAmount($cents)
    {
        return number_format(((int)$cents) / 100, 2, '.', '');
    }

    private function optionalText($value, $maxLength)
    {
        if ($value === null || trim((string)$value) === '') {
            return null;
        }
        $text = trim((string)$value);
        if (strlen($text) > $maxLength) {
            throw new InvalidArgumentException('Text value cannot exceed ' . $maxLength . ' characters.');
        }
        return $text;
    }

    private function requiredText($value, $name, $maxLength)
    {
        $text = $this->optionalText($value, $maxLength);
        if ($text === null) {
            throw new InvalidArgumentException($name . ' is required.');
        }
        return $text;
    }
}
