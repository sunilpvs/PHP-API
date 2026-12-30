<?php

require_once __DIR__ . '/../../DbController.php';
require_once __DIR__ . '/PayslipCalculator.php';
require_once __DIR__ . '/PayrollInputGuard.php';

class PayslipConflictException extends RuntimeException
{
}

class PayslipNotFoundException extends RuntimeException
{
}

class Payslip
{
    private $conn;

    public function __construct($connection = null)
    {
        $this->conn = $connection ?: new DBController();
    }

    public static function period($value): string
    {
        $value = is_string($value) ? trim($value) : '';
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (!$date || $date->format('Y-m-d') !== $value || $date->format('d') !== '01') {
            throw new InvalidArgumentException('payroll_period must be the first day of a month (YYYY-MM-01).');
        }

        return $value;
    }

    private static function positiveId($value, string $field): int
    {
        if ((!is_int($value) && !is_string($value)) || !preg_match('/^[1-9][0-9]{0,17}$/D', (string)$value)) {
            throw new InvalidArgumentException($field . ' must be a positive integer.');
        }

        return (int)$value;
    }

    private static function idList($values, string $field): array
    {
        if (!is_array($values) || !$values || count($values) > 5000) {
            throw new InvalidArgumentException($field . ' must be a non-empty array of at most 5000 IDs.');
        }

        $ids = [];
        foreach ($values as $value) {
            $ids[] = self::positiveId($value, $field);
        }

        return array_values(array_unique($ids));
    }

    private function transaction(callable $callback)
    {
        return $this->conn->runTransaction(function () use ($callback) {
            return $callback();
        });
    }

    private function insertId(): int
    {
        $row = $this->conn->runSingle('SELECT LAST_INSERT_ID() AS id');
        return (int)$row['id'];
    }

    private function monthBounds(string $period): array
    {
        $start = new DateTimeImmutable($period);
        return [$start->format('Y-m-d'), $start->modify('last day of this month')->format('Y-m-d')];
    }

    private function findApplicableSalaryRecord(int $employeeId, string $period, bool $forUpdate = false)
    {
        [$monthStart, $monthEnd] = $this->monthBounds($period);
        $query = 'SELECT sal.id AS salary_id, sal.effective_from AS salary_effective_from,
                         sal.effective_to AS salary_effective_to, sal.gross,
                         sal.increment, sal.revision_type, sal.notes
                  FROM tbl_salary sal
                  WHERE sal.employee_id = ?
                    AND sal.effective_from <= ?
                    AND (sal.effective_to IS NULL OR sal.effective_to >= ?)
                  ORDER BY sal.effective_from DESC, sal.id DESC
                  LIMIT 1';
        if ($forUpdate) {
            $query .= ' FOR UPDATE';
        }

        return $this->conn->runSingle($query, [$employeeId, $monthEnd, $monthStart]);
    }

    private function findApplicableSalaryComponents(
        int $employeeId,
        int $salaryId,
        string $period,
        bool $forUpdate = false
    ) {
        [$monthStart, $monthEnd] = $this->monthBounds($period);
        $query = 'SELECT sc.id AS salary_components_id, sc.basic, sc.hra,
                         sc.other_allowances, sc.esi, sc.provident_fund,
                         sc.professional_tax, sc.total_deductions, sc.total_earnings,
                         sc.net_salary, sc.effective_from AS components_effective_from,
                         sc.effective_to AS components_effective_to
                  FROM tbl_salary_components sc
                  WHERE sc.employee_id = ? AND sc.salary_id = ?
                    AND sc.effective_from <= ?
                    AND (sc.effective_to IS NULL OR sc.effective_to >= ?)
                  ORDER BY sc.effective_from DESC, sc.id DESC
                  LIMIT 1';
        if ($forUpdate) {
            $query .= ' FOR UPDATE';
        }

        return $this->conn->runSingle(
            $query,
            [$employeeId, $salaryId, $monthEnd, $monthStart]
        );
    }

    private function findApplicableSalary(int $employeeId, string $period, bool $forUpdate = false)
    {
        $salary = $this->findApplicableSalaryRecord($employeeId, $period, $forUpdate);
        if (!$salary) {
            return null;
        }

        $components = $this->findApplicableSalaryComponents(
            $employeeId,
            (int)$salary['salary_id'],
            $period,
            $forUpdate
        );
        if (!$components) {
            return null;
        }

        return array_merge($salary, $components);
    }

    private function professionalTaxProfile(int $employeeId): array
    {
        $profile = $this->conn->runSingle(
            'SELECT c.gender, loc.state AS office_state
             FROM tbl_employee e
             JOIN tbl_contact c ON c.id = e.contact_id
             LEFT JOIN mas_office_location loc ON loc.id = e.office_location_id
             WHERE e.id = ? FOR UPDATE',
            [$employeeId]
        );
        if (!$profile) {
            throw new PayslipNotFoundException('Employee not found.');
        }

        return $profile;
    }

    private function attendanceSummary(int $employeeId, string $period, bool $forUpdate = false)
    {
        $date = new DateTimeImmutable($period);
        $query = 'SELECT aps.*, a.status AS approval_status, st.code AS approval_code,
                         st.module AS approval_module
                  FROM tbl_attendance_payroll_summary aps
                  JOIN tbl_attendance_approval a ON a.id = aps.approval_id
                  LEFT JOIN tbl_status st ON st.id = a.status
                  WHERE aps.employee_id = ? AND aps.year = ? AND aps.month = ?';
        if ($forUpdate) {
            $query .= ' FOR UPDATE';
        }

        return $this->conn->runSingle($query, [$employeeId, (int)$date->format('Y'), (int)$date->format('n')]);
    }

    private function tdsMonth(string $period, bool $forUpdate = false)
    {
        $query = 'SELECT id, status FROM hr_tds_month WHERE payroll_period = ?';
        if ($forUpdate) {
            $query .= ' FOR UPDATE';
        }
        return $this->conn->runSingle($query, [$period]);
    }

    private function tdsItem(int $monthId, int $employeeId, bool $forUpdate = false)
    {
        $query = 'SELECT id, tds_amount, status, locked_by, locked_at FROM hr_tds_month_item
                  WHERE tds_month_id = ? AND employee_id = ?';
        if ($forUpdate) {
            $query .= ' FOR UPDATE';
        }
        return $this->conn->runSingle($query, [$monthId, $employeeId]);
    }

    private function employeeApplicableForTds(int $employeeId, string $period): bool
    {
        $employee = $this->conn->runSingle(
            'SELECT tds_applicable FROM tbl_employee WHERE id = ?',
            [$employeeId]
        );
        if (!$employee) {
            return false;
        }

        $event = $this->conn->runSingle(
            'SELECT new_value
             FROM hr_tds_applicability_audit
             WHERE employee_id = ? AND effective_period <= ?
             ORDER BY effective_period DESC, id DESC
             LIMIT 1',
            [$employeeId, $period]
        );
        if ($event) {
            return (bool)$event['new_value'];
        }

        $futureEvent = $this->conn->runSingle(
            'SELECT old_value
             FROM hr_tds_applicability_audit
             WHERE employee_id = ? AND effective_period > ?
             ORDER BY effective_period, id
             LIMIT 1',
            [$employeeId, $period]
        );

        return $futureEvent ? (bool)$futureEvent['old_value'] : (bool)$employee['tds_applicable'];
    }

    private function advanceMonth(string $period, bool $forUpdate = false)
    {
        $query = 'SELECT id, status, source_type
                  FROM hr_advance_month
                  WHERE payroll_period = ?';
        if ($forUpdate) {
            $query .= ' FOR UPDATE';
        }
        return $this->conn->runSingle($query, [$period]);
    }

    private function advanceItems(int $monthId, int $employeeId, bool $forUpdate = false): array
    {
        $query = 'SELECT i.id, i.advance_id, a.advance_ref, i.emi_amount,
                         i.deduction_amount, i.action, i.correction_amount,
                         i.correction_reason, i.status AS item_lock_status
                  FROM hr_advance_month_item i
                  JOIN hr_employee_advance a ON a.id = i.advance_id
                  WHERE i.advance_month_id = ? AND a.employee_id = ?
                  ORDER BY i.id';
        if ($forUpdate) {
            $query .= ' FOR UPDATE';
        }
        return $this->conn->runQuery($query, [$monthId, $employeeId]);
    }

    private function variableItems(int $employeeId, string $period, bool $forUpdate = false): array
    {
        $query = 'SELECT i.id, i.status, i.amount, i.kind_snapshot, i.pf_amount,
                         i.esi_amount, i.source_period, i.component_name_snapshot,
                         c.code AS component_code
                  FROM hr_variable_component_month m
                  JOIN hr_variable_component_item i ON i.component_month_id = m.id
                  JOIN hr_variable_component c ON c.id = m.component_id
                  WHERE m.payroll_period = ?
                    AND i.employee_id = ?
                    AND i.removed_at IS NULL
                  ORDER BY i.id';
        if ($forUpdate) {
            $query .= ' FOR UPDATE';
        }
        return $this->conn->runQuery($query, [$period, $employeeId]);
    }

    private function applicableAdvances(int $employeeId, string $period): array
    {
        return $this->conn->runQuery(
            'SELECT expected.*
             FROM (
                 SELECT a.id AS advance_id, a.advance_ref, a.status AS advance_status,
                        a.tracking_opening_balance,
                        a.tracking_opening_balance
                          - COALESCE((
                              SELECT SUM(i.deduction_amount + i.correction_amount)
                              FROM hr_advance_month_item i
                              JOIN hr_advance_month m ON m.id = i.advance_month_id
                              WHERE i.advance_id = a.id
                                AND m.status = \'LOCKED\'
                                AND i.status = \'LOCKED\'
                                AND m.payroll_period >= a.tracking_start_period
                                AND m.payroll_period <= ?
                          ), 0)
                          - COALESCE((
                              SELECT SUM(r.amount)
                              FROM hr_advance_principal_repayment r
                              WHERE r.advance_id = a.id
                                AND r.applied_period >= a.tracking_start_period
                                AND r.applied_period <= ?
                          ), 0) AS current_balance,
                        (
                            SELECT t.monthly_emi
                            FROM hr_advance_emi_terms t
                            WHERE t.advance_id = a.id
                              AND t.effective_from_period <= ?
                              AND (t.effective_to_period IS NULL OR t.effective_to_period >= ?)
                            ORDER BY t.effective_from_period DESC
                            LIMIT 1
                        ) AS monthly_emi
                 FROM hr_employee_advance a
                 WHERE a.employee_id = ?
                   AND a.status = \'OPEN\'
                   AND EXISTS (
                       SELECT 1
                       FROM hr_advance_emi_terms t
                       WHERE t.advance_id = a.id
                         AND t.effective_from_period <= ?
                         AND (t.effective_to_period IS NULL OR t.effective_to_period >= ?)
                   )
             ) expected
             WHERE expected.current_balance > 0
             ORDER BY expected.advance_id',
            [$period, $period, $period, $period, $employeeId, $period, $period]
        );
    }

    private function addDiagnostic(array &$diagnostics, array &$blockers, array $diagnostic): void
    {
        $diagnostic['blocking'] = (bool)$diagnostic['blocking'];
        $diagnostics[] = $diagnostic;
        if ($diagnostic['blocking']) {
            $blockers[] = $diagnostic;
        }
    }

    private function employeeRosterEligibility(int $employeeId, string $period): array
    {
        [$monthStart, $monthEnd] = $this->monthBounds($period);
        $employee = $this->conn->runSingle(
            'SELECT e.required_payslip, e.emp_status, c.join_date, c.exit_date
             FROM tbl_employee e
             JOIN tbl_contact c ON c.id = e.contact_id
             WHERE e.id = ?',
            [$employeeId]
        );
        $joinDate = $employee ? substr((string)$employee['join_date'], 0, 10) : null;
        $exitDate = $employee ? substr(trim((string)$employee['exit_date']), 0, 10) : null;
        if ($exitDate === '' || $exitDate === '0000-00-00') {
            $exitDate = null;
        }
        $eligible = $employee
            && (int)$employee['required_payslip'] === 1
            && $joinDate !== null
            && $joinDate !== '0000-00-00'
            && $joinDate <= $monthEnd
            && ($exitDate === null || $exitDate >= $monthStart);

        if (!$employee) {
            $message = 'Employee roster record was not found.';
        } elseif ((int)$employee['required_payslip'] !== 1) {
            $message = 'Payslip is not required for this employee.';
        } elseif ($joinDate === null || $joinDate === '0000-00-00' || $joinDate > $monthEnd) {
            $message = 'Employee did not join by the end of this payroll month.';
        } elseif ($exitDate === null) {
            $message = 'Employee has no exit date and is eligible for this payroll month.';
        } else {
            $message = $eligible
                ? 'Employee is eligible for this payroll month.'
                : 'Employee exited before this payroll month.';
        }

        return [
            'source' => 'ELIGIBILITY',
            'component' => 'Employee roster eligibility',
            'status' => $eligible ? 'ELIGIBLE' : 'INELIGIBLE',
            'code' => $eligible ? 'EMPLOYEE_ELIGIBLE' : 'EMPLOYEE_INELIGIBLE',
            'message' => $message,
            'required_payslip' => $employee ? (bool)$employee['required_payslip'] : null,
            'employee_status_id' => $employee && array_key_exists('emp_status', $employee)
                ? (int)$employee['emp_status']
                : null,
            'join_date' => $joinDate,
            'exit_date' => $exitDate,
            'blocking' => !$eligible
        ];
    }

    private function readinessDetails(int $employeeId, string $period, bool $forUpdate = false): array
    {
        $diagnostics = [];
        $blockers = [];
        $this->addDiagnostic(
            $diagnostics,
            $blockers,
            $this->employeeRosterEligibility($employeeId, $period)
        );
        $salary = $this->findApplicableSalaryRecord($employeeId, $period, $forUpdate);
        $salaryComponents = $salary
            ? $this->findApplicableSalaryComponents(
                $employeeId,
                (int)$salary['salary_id'],
                $period,
                $forUpdate
            )
            : null;

        $this->addDiagnostic($diagnostics, $blockers, [
            'source' => 'SALARY',
            'component' => 'Salary record',
            'status' => $salary ? 'READY' : 'MISSING',
            'code' => $salary ? 'SALARY_RECORD_AVAILABLE' : 'SALARY_RECORD_MISSING',
            'message' => $salary
                ? 'An applicable salary record is available.'
                : 'No applicable salary record exists for this payroll month.',
            'blocking' => !$salary
        ]);

        $componentDefinitions = [
            ['BASIC', 'Basic Salary', 'basic', 'EARNING'],
            ['HRA', 'HRA', 'hra', 'EARNING'],
            ['OTHER_ALLOWANCES', 'Other Allowances', 'other_allowances', 'EARNING'],
            ['PROVIDENT_FUND', 'Provident Fund', 'provident_fund', 'DEDUCTION'],
            ['ESI', 'ESI', 'esi', 'DEDUCTION']
        ];
        $salaryComponentDetails = [];
        foreach ($componentDefinitions as [$code, $name, $field, $type]) {
            $amount = $salaryComponents ? $salaryComponents[$field] : null;
            $available = $amount !== null;
            $component = [
                'source' => 'SALARY_COMPONENTS',
                'component' => $name,
                'component_code' => $code,
                'code' => $available ? 'SALARY_COMPONENT_AVAILABLE' : 'SALARY_COMPONENT_MISSING',
                'category' => $type,
                'status' => $available ? 'READY' : 'MISSING',
                'message' => $available
                    ? 'Salary component is available for this payroll month.'
                    : 'No applicable salary component record exists for this payroll month.',
                'monthly_amount' => $amount,
                'salary_components_id' => $salaryComponents
                    ? (int)$salaryComponents['salary_components_id']
                    : null,
                'blocking' => !$available
            ];
            $salaryComponentDetails[] = $component;
            $this->addDiagnostic($diagnostics, $blockers, $component);
        }

        $attendance = $this->attendanceSummary($employeeId, $period, $forUpdate);
        $attendanceApproved = $attendance
            && strtoupper(trim((string)$attendance['approval_code'])) === 'A'
            && strtoupper(trim((string)$attendance['approval_module'])) === 'HRSM';
        $this->addDiagnostic($diagnostics, $blockers, [
            'source' => 'ATTENDANCE',
            'component' => 'Attendance payroll summary',
            'status' => !$attendance ? 'MISSING' : ($attendanceApproved ? 'READY' : 'NOT_APPROVED'),
            'code' => !$attendance ? 'SUMMARY_MISSING' : ($attendanceApproved ? 'SUMMARY_APPROVED' : 'NOT_APPROVED'),
            'message' => !$attendance
                ? 'No attendance payroll summary exists for this employee and month.'
                : ($attendanceApproved
                    ? 'Approved attendance payroll summary is available.'
                    : 'Attendance approval is not currently approved.'),
            'approval_code' => $attendance ? $attendance['approval_code'] : null,
            'paid_days' => $attendance ? $attendance['paid_days'] : null,
            'lop_days' => $attendance ? $attendance['lop_days'] : null,
            'blocking' => !$attendanceApproved
        ]);

        $tdsMonth = $this->tdsMonth($period, $forUpdate);
        $tdsItem = $tdsMonth
            ? $this->tdsItem((int)$tdsMonth['id'], $employeeId, $forUpdate)
            : null;
        $tdsApplicable = $this->employeeApplicableForTds($employeeId, $period) || (bool)$tdsItem;
        if (!$tdsApplicable) {
            $tdsStatus = 'NOT_APPLICABLE';
            $tdsCode = 'NOT_APPLICABLE';
            $tdsMessage = 'TDS is not applicable to this employee for this payroll period.';
            $tdsBlocking = false;
        } elseif (!$tdsMonth) {
            $tdsStatus = 'MISSING';
            $tdsCode = 'MONTH_MISSING';
            $tdsMessage = 'TDS month has not been created.';
            $tdsBlocking = true;
        } elseif (!$tdsItem) {
            $tdsStatus = 'MISSING';
            $tdsCode = 'ITEM_MISSING';
            $tdsMessage = 'The applicable employee is missing from the locked TDS roster.';
            $tdsBlocking = true;
        } elseif (($tdsItem['status'] ?? 'OPEN') !== 'LOCKED') {
            $tdsStatus = 'OPEN';
            $tdsCode = 'RECORD_OPEN';
            $tdsMessage = 'The employee TDS record is not locked.';
            $tdsBlocking = true;
        } elseif ($tdsItem['tds_amount'] === null) {
            $tdsStatus = 'MISSING';
            $tdsCode = 'AMOUNT_MISSING';
            $tdsMessage = 'The employee TDS item has no amount.';
            $tdsBlocking = true;
        } else {
            $tdsStatus = 'LOCKED';
            $tdsCode = 'TDS_LOCKED';
            $tdsMessage = 'Locked TDS amount is available.';
            $tdsBlocking = false;
        }
        $this->addDiagnostic($diagnostics, $blockers, [
            'source' => 'TDS',
            'component' => 'TDS',
            'status' => $tdsStatus,
            'code' => $tdsCode,
            'message' => $tdsMessage,
            'applicable' => $tdsApplicable,
            'month_status' => $tdsMonth ? $tdsMonth['status'] : null,
            'item_lock_status' => $tdsItem['status'] ?? null,
            'effective_lock_status' => $tdsItem['status'] ?? 'OPEN',
            'amount' => $tdsItem ? $tdsItem['tds_amount'] : null,
            'blocking' => $tdsBlocking
        ]);

        $advanceMonth = $this->advanceMonth($period, $forUpdate);
        $advanceItems = $advanceMonth
            ? $this->advanceItems((int)$advanceMonth['id'], $employeeId, $forUpdate)
            : [];
        $advanceRecords = [];
        foreach ($this->applicableAdvances($employeeId, $period) as $advance) {
            $advanceRecords[(int)$advance['advance_id']] = [
                'advance_id' => (int)$advance['advance_id'],
                'advance_ref' => $advance['advance_ref'],
                'current_balance' => $advance['current_balance'],
                'monthly_emi' => $advance['monthly_emi'],
                'item' => null
            ];
        }
        foreach ($advanceItems as $item) {
            $advanceId = (int)$item['advance_id'];
            if (!isset($advanceRecords[$advanceId])) {
                $advanceRecords[$advanceId] = [
                    'advance_id' => $advanceId,
                    'advance_ref' => $item['advance_ref'],
                    'current_balance' => null,
                    'monthly_emi' => $item['emi_amount'],
                    'item' => $item
                ];
            } else {
                $advanceRecords[$advanceId]['item'] = $item;
            }
        }

        if (!$advanceRecords) {
            $this->addDiagnostic($diagnostics, $blockers, [
                'source' => 'ADVANCE',
                'component' => 'Advance',
                'status' => 'NOT_APPLICABLE',
                'code' => 'NOT_APPLICABLE',
                'message' => 'No applicable employee advance exists for this payroll period.',
                'applicable' => false,
                'blocking' => false
            ]);
        } else {
            foreach ($advanceRecords as $advance) {
                $item = $advance['item'];
                if (!$advanceMonth) {
                    $status = 'MISSING';
                    $code = 'MONTH_MISSING';
                    $message = 'No advance month record exists for this payroll period.';
                    $blocking = true;
                } elseif (
                    $advanceMonth['status'] !== 'LOCKED'
                    || $advanceMonth['source_type'] !== 'LIVE'
                ) {
                    $status = $advanceMonth['status'] === 'OPEN' ? 'OPEN' : 'MISSING';
                    $code = 'MONTH_NOT_LIVE_LOCKED';
                    $message = 'A live locked advance month is required.';
                    $blocking = true;
                } elseif (!$item) {
                    $status = 'MISSING';
                    $code = 'ITEM_MISSING';
                    $message = 'This applicable advance is missing from the locked advance month.';
                    $blocking = true;
                } elseif (($item['item_lock_status'] ?? 'OPEN') !== 'LOCKED') {
                    $status = 'OPEN';
                    $code = 'ITEM_NOT_LOCKED';
                    $message = 'This advance record is open; lock it before payroll.';
                    $blocking = true;
                } else {
                    $status = 'LOCKED';
                    $code = 'ADVANCE_LOCKED';
                    $message = 'Locked advance deduction is available.';
                    $blocking = false;
                }

                $this->addDiagnostic($diagnostics, $blockers, [
                    'source' => 'ADVANCE',
                    'component' => 'Advance ' . $advance['advance_ref'],
                    'status' => $status,
                    'code' => $code,
                    'message' => $message,
                    'applicable' => true,
                    'advance_id' => $advance['advance_id'],
                    'advance_ref' => $advance['advance_ref'],
                    'monthly_emi' => $advance['monthly_emi'],
                    'current_balance' => $advance['current_balance'],
                    'deduction_amount' => $item ? $item['deduction_amount'] : null,
                    'correction_amount' => $item ? $item['correction_amount'] : null,
                    'blocking' => $blocking
                ]);
            }
        }

        $variableItems = $this->variableItems($employeeId, $period, $forUpdate);
        if (!$variableItems) {
            $this->addDiagnostic($diagnostics, $blockers, [
                'source' => 'VARIABLE_COMPONENT',
                'component' => 'Variable components',
                'status' => 'NO_RECORD',
                'code' => 'ITEMS_MISSING',
                'message' => 'No variable-component items exist for this employee and month.',
                'applicable' => false,
                'blocking' => false
            ]);
        } else {
            foreach ($variableItems as $item) {
                $isOpen = $item['status'] === 'OPEN';
                $validStatus = in_array($item['status'], ['OPEN', 'LOCKED'], true);
                $this->addDiagnostic($diagnostics, $blockers, [
                    'source' => 'VARIABLE_COMPONENT',
                    'component' => (string)$item['component_name_snapshot'],
                    'status' => $validStatus ? $item['status'] : 'UNKNOWN',
                    'code' => $isOpen ? 'ITEM_OPEN' : ($validStatus ? 'ITEM_LOCKED' : 'ITEM_STATUS_UNKNOWN'),
                    'message' => $isOpen
                        ? 'A variable-component item is still open.'
                        : ($validStatus
                            ? 'Locked variable-component item is available.'
                            : 'Variable-component item has an unsupported status.'),
                    'applicable' => true,
                    'item_id' => (int)$item['id'],
                    'source_period' => $item['source_period'],
                    'kind' => $item['kind_snapshot'],
                    'amount' => $item['amount'],
                    'blocking' => !$validStatus || $isOpen
                ]);
            }
        }

        return [
            'diagnostics' => $diagnostics,
            'blockers' => $blockers,
            'salary_record' => $salary,
            'salary_components_record' => $salaryComponents,
            'salary_components' => $salaryComponentDetails
        ];
    }

    private function blockers(int $employeeId, string $period, bool $forUpdate = false): array
    {
        return $this->readinessDetails($employeeId, $period, $forUpdate)['blockers'];
    }

    public function listByPeriod($period, $status = null): array
    {
        $period = self::period($period);
        if ($status !== null && !in_array($status, ['OPEN', 'LOCKED'], true)) {
            throw new InvalidArgumentException('status must be OPEN or LOCKED.');
        }

        $query = 'SELECT p.id AS payslip_id, p.employee_id, p.payroll_period,
                         p.status, e.emp_code AS employee_code,
                         CONCAT_WS(\' \', c.f_name, c.l_name) AS employee_name,
                         (SELECT MAX(s.version_no)
                          FROM hr_payslip_snapshot s
                          WHERE s.payslip_id = p.id) AS snapshot_version
                  FROM hr_payslip p
                  JOIN tbl_employee e ON e.id = p.employee_id
                  LEFT JOIN tbl_contact c ON c.id = e.contact_id
                  WHERE p.payroll_period = ?';
        $params = [$period];
        if ($status !== null) {
            $query .= ' AND p.status = ?';
            $params[] = $status;
        }
        $query .= ' ORDER BY employee_name, p.employee_id';
        $rows = $this->conn->runQuery($query, $params);

        foreach ($rows as &$row) {
            $row['payslip_id'] = (int)$row['payslip_id'];
            $row['employee_id'] = (int)$row['employee_id'];
            $row['snapshot_version'] = $row['snapshot_version'] === null
                ? null
                : (int)$row['snapshot_version'];
            $row['blockers'] = $row['status'] === 'OPEN'
                ? $this->blockers((int)$row['employee_id'], $period)
                : [];
            $row['readiness'] = $row['status'] === 'LOCKED'
                ? 'LOCKED'
                : (empty($row['blockers']) ? 'READY' : 'PENDING');
        }
        unset($row);

        return ['total' => count($rows), 'data' => $rows];
    }

    private function employeeProfile(int $employeeId): array
    {
        $employee = $this->conn->runSingle(
            'SELECT e.id AS employee_id, e.emp_code AS employee_code,
                    e.old_emp_code, e.uan, e.esi_no, e.pan_no, e.emp_status AS emp_status_id, 
                    s.status AS emp_status,
                    e.required_payslip, c.f_name, c.l_name, c.join_date,
                    c.email, c.mobile, d.name AS department,
                    des.name AS designation, loc.name AS location
             FROM tbl_employee e
             JOIN tbl_contact c ON c.id = e.contact_id
             LEFT JOIN tbl_status s ON s.id = e.emp_status
             LEFT JOIN tbl_department d ON d.id = c.department
             LEFT JOIN tbl_designation des ON des.id = c.designation
             LEFT JOIN mas_office_location loc ON loc.id = e.office_location_id
             WHERE e.id = ?',
            [$employeeId]
        );
        if (!$employee) {
            throw new PayslipNotFoundException('Employee not found.');
        }

        $employee['employee_id'] = (int)$employee['employee_id'];
        $employee['required_payslip'] = (bool)$employee['required_payslip'];
        return $employee;
    }

    private function snapshotVersions(int $payslipId): array
    {
        $versions = $this->conn->runQuery(
            "SELECT hps.id AS snapshot_id, hps.version_no, hps.status, hps.employee_id, hps.payroll_period,
                    hps.employee_details, hps.salary_id, hps.salary_components_id,
                    hps.attendance_approval_id, hps.paid_days, hps.lop_days, hps.calendar_days,
                    hps.total_earnings, hps.total_deductions, hps.net_pay, 
                    concat(con.f_name, ' ', con.l_name) AS locked_by, hps.locked_at
             FROM hr_payslip_snapshot hps
             LEFT JOIN tbl_users u on u.id = hps.locked_by
             LEFT JOIN tbl_contact con ON con.id = u.contact_id
             WHERE hps.payslip_id = ?
             ORDER BY hps.version_no DESC",
            [$payslipId]
        );
        if (!$versions) {
            return [];
        }

        $snapshotIds = array_map(static function (array $version): int {
            return (int)$version['snapshot_id'];
        }, $versions);
        $lines = $this->conn->runQuery(
            'SELECT snapshot_id, line_type, source_type, line_code, line_name,
                    source_period, monthly_amount, calculation_basis, amount
             FROM hr_payslip_snapshot_line
             WHERE snapshot_id IN (' . implode(',', array_fill(0, count($snapshotIds), '?')) . ')
             ORDER BY snapshot_id, id',
            $snapshotIds
        );
        $linesBySnapshot = [];
        foreach ($lines as $line) {
            $snapshotId = (int)$line['snapshot_id'];
            unset($line['snapshot_id']);
            $linesBySnapshot[$snapshotId][] = $line;
        }

        foreach ($versions as &$version) {
            $snapshotId = (int)$version['snapshot_id'];
            $version['snapshot_id'] = $snapshotId;
            $version['version_no'] = (int)$version['version_no'];
            $version['employee_details'] = json_decode(
                $version['employee_details'],
                true,
                512,
                JSON_THROW_ON_ERROR
            );
            $version['lines'] = $linesBySnapshot[$snapshotId] ?? [];
        }
        unset($version);

        return $versions;
    }

    public function detailsById($payslipId): array
    {
        $payslipId = self::positiveId($payslipId, 'payslip_id');
        $payslip = $this->conn->runSingle(
            'SELECT id AS payslip_id, employee_id, payroll_period, status,
                    created_at, updated_at
             FROM hr_payslip
             WHERE id = ?',
            [$payslipId]
        );
        if (!$payslip) {
            throw new PayslipNotFoundException('Payslip not found.');
        }

        $employeeId = (int)$payslip['employee_id'];
        $period = (string)$payslip['payroll_period'];
        $readiness = $this->readinessDetails($employeeId, $period);
        $blockers = $payslip['status'] === 'OPEN' ? $readiness['blockers'] : [];

        return [
            'payslip' => [
                'payslip_id' => (int)$payslip['payslip_id'],
                'employee_id' => $employeeId,
                'payroll_period' => $period,
                'status' => $payslip['status'],
                'readiness' => $payslip['status'] === 'LOCKED'
                    ? 'LOCKED'
                    : (empty($blockers) ? 'READY' : 'PENDING'),
                'created_at' => $payslip['created_at'],
                'updated_at' => $payslip['updated_at']
            ],
            'employee' => $this->employeeProfile($employeeId),
            'salary' => [
                'record' => $readiness['salary_record'],
                'components_record' => $readiness['salary_components_record'],
                'components' => $readiness['salary_components']
            ],
            'diagnostics' => $readiness['diagnostics'],
            'blockers' => $blockers,
            'versions' => $this->snapshotVersions($payslipId)
        ];
    }

    public function refreshPeriod($period, $userId): array
    {
        $period = self::period($period);
        $userId = self::positiveId($userId, 'user_id');
        $monthEnd = $this->monthBounds($period)[1];

        return $this->transaction(function () use ($period, $userId, $monthEnd) {
            $existingRoster = $this->conn->runSingle(
                'SELECT COUNT(*) AS row_count FROM hr_payslip WHERE payroll_period = ?',
                [$period]
            );
            $action = (int)$existingRoster['row_count'] === 0 ? 'CREATE_ROSTER' : 'REFRESH_ADD';
            $eligible = $this->conn->runQuery(
                "SELECT e.id AS employee_id
                 FROM tbl_employee e
                 JOIN tbl_contact c ON c.id = e.contact_id
                 WHERE e.required_payslip = 1
                   AND c.join_date <= ?
                   AND (c.exit_date IS NULL
                        OR TRIM(CAST(c.exit_date AS CHAR)) IN ('', '0000-00-00')
                        OR c.exit_date >= ?)
                 ORDER BY e.id",
                [$monthEnd, $period]
            );

            $createdCount = 0;
            foreach ($eligible as $employee) {
                $employeeId = (int)$employee['employee_id'];
                $this->conn->runQuery(
                    'INSERT INTO hr_payslip (employee_id, payroll_period, status, created_by)
                     VALUES (?, ?, \'OPEN\', ?)
                     ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)',
                    [$employeeId, $period, $userId]
                );
                $inserted = $this->conn->runSingle('SELECT ROW_COUNT() AS inserted');
                if ((int)$inserted['inserted'] === 1) {
                    $createdCount++;
                    $payslip = $this->conn->runSingle(
                        'SELECT id FROM hr_payslip WHERE employee_id = ? AND payroll_period = ?',
                        [$employeeId, $period]
                    );
                    $this->audit(
                        (int)$payslip['id'],
                        null,
                        $action,
                        null,
                        'OPEN',
                        null,
                        ['employee_id' => $employeeId, 'payroll_period' => $period],
                        $userId
                    );
                }
            }

            return [
                'payroll_period' => $period,
                'created_count' => $createdCount,
                'existing_count' => count($eligible) - $createdCount
            ];
        });
    }

    public function lockRows($period, $payslipIds, $userId): array
    {
        $period = self::period($period);
        $userId = self::positiveId($userId, 'user_id');
        $ids = $payslipIds === null ? null : self::idList($payslipIds, 'payslip_ids');

        $operationLocks = [];
        try {
            return $this->lockRowsWithOperationLocks($period, $ids, $userId, $operationLocks);
        } finally {
            foreach (array_reverse($operationLocks) as $operationLock) {
                PayrollInputGuard::releaseEmployeeLock($this->conn, $operationLock);
            }
        }
    }

    private function lockRowsWithOperationLocks(string $period, ?array $ids, int $userId, array &$operationLocks): array
    {
        return $this->transaction(function () use ($period, $ids, $userId, &$operationLocks) {
            $query = 'SELECT id, employee_id, payroll_period, status
                      FROM hr_payslip WHERE payroll_period = ?';
            $params = [$period];
            if ($ids === null) {
                $query .= ' AND status = \'OPEN\'';
            } else {
                $query .= ' AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
                $params = array_merge($params, $ids);
            }
            $query .= ' ORDER BY id FOR UPDATE';
            $rows = $this->conn->runQuery($query, $params);
            if ($ids !== null && count($rows) !== count($ids)) {
                throw new PayslipNotFoundException('One or more payslips were not found for this payroll period.');
            }

            $results = [];
            $lockedCount = 0;
            $blockedCount = 0;
            $unchangedCount = 0;
            foreach ($rows as $row) {
                $payslipId = (int)$row['id'];
                $employeeId = (int)$row['employee_id'];
                if (!isset($operationLocks[$employeeId])) {
                    $operationLocks[$employeeId] = PayrollInputGuard::acquireEmployeeLock($this->conn, $employeeId);
                }
                if ($row['status'] === 'LOCKED') {
                    $results[] = [
                        'payslip_id' => $payslipId,
                        'employee_id' => $employeeId,
                        'result' => 'ALREADY_LOCKED'
                    ];
                    $unchangedCount++;
                    continue;
                }

                $blockers = $this->blockers($employeeId, $period, true);
                if ($blockers) {
                    $results[] = [
                        'payslip_id' => $payslipId,
                        'employee_id' => $employeeId,
                        'result' => 'BLOCKED',
                        'blockers' => $blockers
                    ];
                    $blockedCount++;
                    continue;
                }

                $snapshotData = $this->loadSnapshotData($employeeId, $period);
                $createdSnapshot = $this->createSnapshot($payslipId, $userId, $snapshotData);
                $snapshotId = $createdSnapshot['id'];
                $this->conn->runQuery(
                    'UPDATE hr_payslip SET status = \'LOCKED\', updated_by = ? WHERE id = ?',
                    [$userId, $payslipId]
                );
                $this->audit(
                    $payslipId,
                    $snapshotId,
                    'LOCK',
                    'OPEN',
                    'LOCKED',
                    null,
                    ['version_no' => $createdSnapshot['version_no']],
                    $userId
                );
                $results[] = [
                    'payslip_id' => $payslipId,
                    'employee_id' => $employeeId,
                    'result' => 'LOCKED',
                    'snapshot_id' => $snapshotId,
                    'version_no' => $createdSnapshot['version_no']
                ];
                $lockedCount++;
            }

            return [
                'payroll_period' => $period,
                'locked_count' => $lockedCount,
                'blocked_count' => $blockedCount,
                'unchanged_count' => $unchangedCount,
                'results' => $results
            ];
        });
    }

    public function unlockRows($payslipIds, $reason, $userId): array
    {
        $ids = self::idList($payslipIds, 'payslip_ids');
        $reason = is_string($reason) ? trim($reason) : '';
        if ($reason === '' || strlen($reason) > 1000) {
            throw new InvalidArgumentException('reason is required and must be at most 1000 characters.');
        }
        $userId = self::positiveId($userId, 'user_id');

        return $this->transaction(function () use ($ids, $reason, $userId) {
            $query = 'SELECT id, employee_id, payroll_period, status
                      FROM hr_payslip
                      WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')
                      ORDER BY id FOR UPDATE';
            $rows = $this->conn->runQuery($query, $ids);
            if (count($rows) !== count($ids)) {
                throw new PayslipNotFoundException('One or more payslips were not found.');
            }

            $results = [];
            $unlockedCount = 0;
            $unchangedCount = 0;
            foreach ($rows as $row) {
                $payslipId = (int)$row['id'];
                if ($row['status'] === 'OPEN') {
                    $results[] = [
                        'payslip_id' => $payslipId,
                        'result' => 'ALREADY_OPEN',
                        'status' => 'OPEN'
                    ];
                    $unchangedCount++;
                    continue;
                }

                $snapshot = $this->conn->runSingle(
                    'SELECT id FROM hr_payslip_snapshot
                     WHERE payslip_id = ? AND status = \'LOCKED\'
                     ORDER BY version_no DESC LIMIT 1 FOR UPDATE',
                    [$payslipId]
                );
                if (!$snapshot) {
                    throw new PayslipConflictException('Locked payslip has no current snapshot.');
                }
                $snapshotId = (int)$snapshot['id'];
                $this->conn->runQuery(
                    'UPDATE hr_payslip_snapshot SET status = \'SUPERSEDED\' WHERE id = ?',
                    [$snapshotId]
                );
                $this->conn->runQuery(
                    'UPDATE hr_payslip SET status = \'OPEN\', updated_by = ? WHERE id = ?',
                    [$userId, $payslipId]
                );
                $this->audit(
                    $payslipId,
                    $snapshotId,
                    'UNLOCK',
                    'LOCKED',
                    'OPEN',
                    $reason,
                    ['snapshot_id' => $snapshotId],
                    $userId
                );
                $results[] = [
                    'payslip_id' => $payslipId,
                    'result' => 'UNLOCKED',
                    'status' => 'OPEN',
                    'superseded_snapshot_id' => $snapshotId
                ];
                $unlockedCount++;
            }

            return [
                'unlocked_count' => $unlockedCount,
                'unchanged_count' => $unchangedCount,
                'results' => $results
            ];
        });
    }

    private function employeeDetails(int $employeeId, string $period, string $paidDays): array
    {
        $employee = $this->conn->runSingle(
            'SELECT e.emp_code, e.uan, e.esi_no, e.pan_no,
                    c.f_name, c.l_name, c.join_date,
                    d.name AS department, des.name AS designation,
                    loc.name AS location
             FROM tbl_employee e
             JOIN tbl_contact c ON c.id = e.contact_id
             LEFT JOIN tbl_department d ON d.id = c.department
             LEFT JOIN tbl_designation des ON des.id = c.designation
             LEFT JOIN mas_office_location loc ON loc.id = e.office_location_id
             WHERE e.id = ? FOR UPDATE',
            [$employeeId]
        );
        if (!$employee) {
            throw new PayslipNotFoundException('Employee not found.');
        }

        $name = trim((string)$employee['f_name'] . ' ' . (string)$employee['l_name']);
        $joiningDate = $employee['join_date']
            ? (new DateTimeImmutable($employee['join_date']))->format('n/j/Y')
            : '';

        return [
            ['label' => 'Employee Name', 'value' => $name],
            ['label' => 'Employee ID', 'value' => (string)$employee['emp_code']],
            ['label' => 'DOJ', 'value' => $joiningDate],
            ['label' => 'Paid Days', 'value' => $paidDays],
            ['label' => 'Location', 'value' => (string)($employee['location'] ?? '')],
            ['label' => 'UAN', 'value' => (string)($employee['uan'] ?? 'NA')],
            ['label' => 'Department', 'value' => (string)($employee['department'] ?? '')],
            ['label' => 'ESI', 'value' => (string)($employee['esi_no'] ?? 'NA')],
            ['label' => 'Designation', 'value' => (string)($employee['designation'] ?? '')],
            ['label' => 'PAN Number', 'value' => (string)($employee['pan_no'] ?? 'NA')]
        ];
    }

    private function loadSnapshotData(int $employeeId, string $period): array
    {
        $salary = $this->findApplicableSalary($employeeId, $period, true);
        $attendance = $this->attendanceSummary($employeeId, $period, true);
        if (!$salary || !$attendance) {
            throw new PayslipConflictException('Required salary or attendance data changed before lock.');
        }

        $tdsMonth = $this->tdsMonth($period, true);
        $tdsItem = $tdsMonth
            ? $this->tdsItem((int)$tdsMonth['id'], $employeeId, true)
            : null;
        if ($this->employeeApplicableForTds($employeeId, $period) || $tdsItem) {
            if (!$tdsMonth || !$tdsItem || ($tdsItem['status'] ?? 'OPEN') !== 'LOCKED') {
                throw new PayslipConflictException('TDS employee record changed before lock.');
            }
            if (!$tdsItem || $tdsItem['tds_amount'] === null) {
                throw new PayslipConflictException('Locked TDS amount changed before lock.');
            }
        }

        $advanceMonth = $this->advanceMonth($period, true);
        $advanceItems = $advanceMonth
            ? $this->advanceItems((int)$advanceMonth['id'], $employeeId, true)
            : [];
        $applicableAdvances = $this->applicableAdvances($employeeId, $period);
        if ($applicableAdvances || $advanceItems) {
            if (
                !$advanceMonth
                || $advanceMonth['status'] !== 'LOCKED'
                || $advanceMonth['source_type'] !== 'LIVE'
            ) {
                throw new PayslipConflictException('Live advance month changed before lock.');
            }
            foreach ($advanceItems as $advanceItem) {
                if (($advanceItem['item_lock_status'] ?? 'OPEN') !== 'LOCKED') {
                    throw new PayslipConflictException('An employee advance record changed before lock. Lock the item before payroll.');
                }
            }
        }

        $paidDays = (string)$attendance['paid_days'];
        $calendarDays = (int)(new DateTimeImmutable($period))->format('t');

        return [
            'employee_id' => $employeeId,
            'payroll_period' => $period,
            'salary' => $salary,
            'tax_profile' => $this->professionalTaxProfile($employeeId),
            'attendance' => $attendance,
            'tds_item' => $tdsItem,
            'advance_items' => $advanceItems,
            'variable_items' => $this->variableItems($employeeId, $period, true),
            'paid_days' => $paidDays,
            'lop_days' => (string)$attendance['lop_days'],
            'calendar_days' => $calendarDays,
            'employee_details' => $this->employeeDetails($employeeId, $period, $paidDays)
        ];
    }

    private function newLine(
        array $line,
        string $sourceType,
        int $sourceId,
        ?string $sourcePeriod = null
    ): array {
        $line['source_type'] = $sourceType;
        $line['salary_components_id'] = null;
        $line['tds_month_item_id'] = null;
        $line['advance_month_item_id'] = null;
        $line['variable_component_item_id'] = null;
        $sourceColumn = [
            'SALARY_COMPONENT' => 'salary_components_id',
            'TDS' => 'tds_month_item_id',
            'ADVANCE' => 'advance_month_item_id',
            'VARIABLE_COMPONENT' => 'variable_component_item_id'
        ][$sourceType];
        $line[$sourceColumn] = $sourceId;
        $line['source_period'] = $sourcePeriod;

        return $line;
    }

    private function makeLines(array $data): array
    {
        $lines = [];
        $salary = $data['salary'];
        $componentsId = (int)$salary['salary_components_id'];
        $paidDays = $data['paid_days'];
        $calendarDays = $data['calendar_days'];

        $salaryComponents = [
            ['BASIC', 'Basic Salary', 'basic', 'EARNING', 'PRORATED'],
            ['HRA', 'HRA', 'hra', 'EARNING', 'PRORATED'],
            ['OTHER_ALLOWANCES', 'Other Allowances', 'other_allowances', 'EARNING', 'PRORATED'],
            ['PROVIDENT_FUND', 'Provident Fund', 'provident_fund', 'DEDUCTION', 'PRORATED'],
            ['ESI', 'ESI', 'esi', 'DEDUCTION', 'PRORATED']
        ];
        foreach ($salaryComponents as [$code, $name, $field, $type, $basis]) {
            $monthlyAmount = (string)$salary[$field];
            $amount = $basis === 'PRORATED'
                ? PayslipCalculator::prorateWhole($monthlyAmount, $paidDays, $calendarDays)
                : PayslipCalculator::centsToAmount(PayslipCalculator::amountToCents($monthlyAmount));
            $lines[] = $this->newLine([
                'line_type' => $type,
                'line_code' => $code,
                'line_name' => $name,
                'monthly_amount' => $monthlyAmount,
                'calculation_basis' => $basis,
                'amount' => $amount
            ], 'SALARY_COMPONENT', $componentsId);
        }

        $earnedGross = PayslipCalculator::prorate(
            (string)$salary['gross'],
            $paidDays,
            $calendarDays
        );
        $professionalTax = PayslipCalculator::professionalTax(
            $data['tax_profile']['office_state'] ?? '',
            $data['tax_profile']['gender'] ?? '',
            (string)$salary['gross'],
            $earnedGross,
            $data['payroll_period']
        );
        $lines[] = $this->newLine([
            'line_type' => 'DEDUCTION',
            'line_code' => 'PROFESSIONAL_TAX',
            'line_name' => 'Professional Tax',
            'monthly_amount' => $professionalTax,
            'calculation_basis' => 'FIXED',
            'amount' => $professionalTax
        ], 'SALARY_COMPONENT', $componentsId);

        if ($data['tds_item'] && $data['tds_item']['tds_amount'] !== null) {
            $lines[] = $this->newLine([
                'line_type' => 'DEDUCTION',
                'line_code' => 'TDS',
                'line_name' => 'TDS',
                'monthly_amount' => null,
                'calculation_basis' => 'LOCKED',
                'amount' => (string)$data['tds_item']['tds_amount']
            ], 'TDS', (int)$data['tds_item']['id']);
        }

        foreach ($data['advance_items'] as $item) {
            $deduction = PayslipCalculator::amountToCents((string)$item['deduction_amount']);
            if ($deduction !== 0) {
                $lines[] = $this->newLine([
                    'line_type' => 'DEDUCTION',
                    'line_code' => 'ADVANCE_' . $item['id'],
                    'line_name' => 'Advance Recovery - ' . $item['advance_ref'],
                    'monthly_amount' => null,
                    'calculation_basis' => 'LOCKED',
                    'amount' => PayslipCalculator::centsToAmount($deduction)
                ], 'ADVANCE', (int)$item['id']);
            }
            $correction = PayslipCalculator::amountToCents(
                (string)$item['correction_amount'],
                'correction_amount',
                true
            );
            if ($correction !== 0) {
                $lines[] = $this->newLine([
                    'line_type' => 'DEDUCTION',
                    'line_code' => 'ADVANCE_CORRECTION_' . $item['id'],
                    'line_name' => 'Advance Adjustment - ' . $item['advance_ref'],
                    'monthly_amount' => null,
                    'calculation_basis' => 'LOCKED',
                    'amount' => PayslipCalculator::centsToAmount($correction)
                ], 'ADVANCE', (int)$item['id']);
            }
        }

        foreach ($data['variable_items'] as $item) {
            $kind = $item['kind_snapshot'];
            if (!in_array($kind, ['EARNING', 'DEDUCTION'], true)) {
                throw new PayslipConflictException('Locked variable component has no valid kind snapshot.');
            }
            $sourcePeriod = (string)$item['source_period'];
            $componentName = (string)$item['component_name_snapshot'];
            $lines[] = $this->newLine([
                'line_type' => $kind,
                'line_code' => 'VC_ITEM_' . $item['id'],
                'line_name' => $componentName,
                'monthly_amount' => null,
                'calculation_basis' => 'LOCKED',
                'amount' => (string)$item['amount']
            ], 'VARIABLE_COMPONENT', (int)$item['id'], $sourcePeriod);

            foreach (['pf_amount' => 'VARIABLE_PF_', 'esi_amount' => 'VARIABLE_ESI_'] as $field => $prefix) {
                $amount = PayslipCalculator::amountToCents((string)$item[$field]);
                if ($amount !== 0) {
                    $label = $field === 'pf_amount' ? 'PF' : 'ESI';
                    $lines[] = $this->newLine([
                        'line_type' => 'DEDUCTION',
                        'line_code' => $prefix . $item['id'],
                        'line_name' => $label . ' - ' . $componentName,
                        'monthly_amount' => null,
                        'calculation_basis' => 'LOCKED',
                        'amount' => PayslipCalculator::centsToAmount($amount)
                    ], 'VARIABLE_COMPONENT', (int)$item['id'], $sourcePeriod);
                }
            }
        }

        return $lines;
    }

    private function createSnapshot(int $payslipId, int $userId, array $data): array
    {
        $version = $this->conn->runSingle(
            'SELECT COALESCE(MAX(version_no), 0) + 1 AS next_version
             FROM hr_payslip_snapshot WHERE payslip_id = ?',
            [$payslipId]
        );
        $versionNo = (int)$version['next_version'];
        $lines = $this->makeLines($data);
        $earningCents = 0;
        $deductionCents = 0;
        foreach ($lines as $line) {
            $amountCents = PayslipCalculator::amountToCents(
                (string)$line['amount'],
                'line_amount',
                true
            );
            if ($line['line_type'] === 'EARNING') {
                $earningCents += $amountCents;
            } else {
                $deductionCents += $amountCents;
            }
        }

        $this->conn->runQuery(
            'INSERT INTO hr_payslip_snapshot
             (payslip_id, version_no, status, employee_id, payroll_period,
              employee_details, salary_id, salary_components_id, attendance_approval_id,
              paid_days, lop_days, calendar_days, total_earnings, total_deductions,
              net_pay, locked_by)
             VALUES (?, ?, \'LOCKED\', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $payslipId,
                $versionNo,
                $data['employee_id'],
                $data['payroll_period'],
                json_encode($data['employee_details'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                $data['salary']['salary_id'],
                $data['salary']['salary_components_id'],
                $data['attendance']['approval_id'],
                $data['paid_days'],
                $data['lop_days'],
                $data['calendar_days'],
                PayslipCalculator::centsToAmount($earningCents),
                PayslipCalculator::centsToAmount($deductionCents),
                PayslipCalculator::centsToAmount($earningCents - $deductionCents),
                $userId
            ]
        );
        $snapshotId = $this->insertId();

        foreach ($lines as $line) {
            $this->conn->runQuery(
                'INSERT INTO hr_payslip_snapshot_line
                 (snapshot_id, line_type, source_type, line_code, line_name,
                  salary_components_id, tds_month_item_id, advance_month_item_id,
                  variable_component_item_id, source_period, monthly_amount,
                  calculation_basis, amount)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $snapshotId,
                    $line['line_type'],
                    $line['source_type'],
                    $line['line_code'],
                    $line['line_name'],
                    $line['salary_components_id'],
                    $line['tds_month_item_id'],
                    $line['advance_month_item_id'],
                    $line['variable_component_item_id'],
                    $line['source_period'],
                    $line['monthly_amount'],
                    $line['calculation_basis'],
                    $line['amount']
                ]
            );
        }

        return ['id' => $snapshotId, 'version_no' => $versionNo];
    }

    private function audit(
        int $payslipId,
        ?int $snapshotId,
        string $action,
        ?string $oldStatus,
        ?string $newStatus,
        ?string $reason,
        array $details,
        int $userId
    ): void {
        $this->conn->runQuery(
            'INSERT INTO hr_payslip_audit
             (payslip_id, snapshot_id, action, old_status, new_status, reason, details, acted_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $payslipId,
                $snapshotId,
                $action,
                $oldStatus,
                $newStatus,
                $reason,
                json_encode($details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                $userId
            ]
        );
    }

    public function getSnapshotForPdf($payslipId, $snapshotId = null): array
    {
        $payslipId = self::positiveId($payslipId, 'payslip_id');
        if ($snapshotId !== null) {
            $snapshotId = self::positiveId($snapshotId, 'snapshot_id');
            $snapshot = $this->conn->runSingle(
                'SELECT s.*, p.status AS payslip_status
                 FROM hr_payslip_snapshot s
                 JOIN hr_payslip p ON p.id = s.payslip_id
                 WHERE s.id = ? AND s.payslip_id = ?',
                [$snapshotId, $payslipId]
            );
        } else {
            $snapshot = $this->conn->runSingle(
                'SELECT s.*, p.status AS payslip_status
                 FROM hr_payslip_snapshot s
                 JOIN hr_payslip p ON p.id = s.payslip_id
                 WHERE s.payslip_id = ? AND s.status = \'LOCKED\'
                   AND p.status = \'LOCKED\'
                 ORDER BY s.version_no DESC LIMIT 1',
                [$payslipId]
            );
        }

        if (!$snapshot) {
            throw new PayslipNotFoundException('Locked payslip snapshot not found.');
        }
        if (!in_array($snapshot['status'], ['LOCKED', 'SUPERSEDED'], true)) {
            throw new PayslipConflictException('The requested payslip snapshot is not available.');
        }

        $lines = $this->conn->runQuery(
            'SELECT line_type, source_type, line_code, line_name,
                    source_period, monthly_amount, calculation_basis, amount
             FROM hr_payslip_snapshot_line
             WHERE snapshot_id = ?
             ORDER BY id',
            [(int)$snapshot['id']]
        );

        return ['snapshot' => $snapshot, 'lines' => $lines];
    }
}
