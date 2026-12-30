<?php

require_once __DIR__ . '/../../DbController.php';

class PayslipReport
{
    private $conn;

    public function __construct($connection = null)
    {
        $this->conn = $connection ?: new DBController();
    }

    private static function optionalPositiveId($value, string $field): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        $raw = trim((string)$value);
        if (!ctype_digit($raw) || (int)$raw <= 0) {
            throw new InvalidArgumentException($field . ' must be a positive integer.');
        }
        return (int)$raw;
    }

    private static function reportPeriod($value, string $field): string
    {
        $raw = trim((string)$value);
        if (preg_match('/^\d{4}-\d{2}$/D', $raw)) {
            $raw .= '-01';
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $raw);
        if (!$date || $date->format('Y-m-d') !== $raw || $date->format('d') !== '01') {
            throw new InvalidArgumentException($field . ' must be a payroll month (YYYY-MM or YYYY-MM-01).');
        }
        return $raw;
    }

    public static function normalizeFilters(array $input): array
    {
        $hasPeriod = isset($input['payroll_period']) && trim((string)$input['payroll_period']) !== '';
        $hasFrom = isset($input['from_period']) && trim((string)$input['from_period']) !== '';
        $hasTo = isset($input['to_period']) && trim((string)$input['to_period']) !== '';
        $hasFy = isset($input['fy_start_year']) && trim((string)$input['fy_start_year']) !== '';
        $rangeSelectors = (int)$hasPeriod + (int)($hasFrom || $hasTo) + (int)$hasFy;

        if ($rangeSelectors > 1) {
            throw new InvalidArgumentException(
                'Use payroll_period, from_period/to_period, or fy_start_year, but not more than one.'
            );
        }
        if ($hasFrom !== $hasTo) {
            throw new InvalidArgumentException('from_period and to_period must be provided together.');
        }

        if ($hasPeriod) {
            $start = self::reportPeriod($input['payroll_period'], 'payroll_period');
            $end = $start;
            $mode = 'MONTH';
        } elseif ($hasFrom) {
            $start = self::reportPeriod($input['from_period'], 'from_period');
            $end = self::reportPeriod($input['to_period'], 'to_period');
            if ($end < $start) {
                throw new InvalidArgumentException('to_period cannot be earlier than from_period.');
            }
            $mode = 'RANGE';
        } elseif ($hasFy) {
            $rawYear = trim((string)$input['fy_start_year']);
            if (!ctype_digit($rawYear) || (int)$rawYear < 2000 || (int)$rawYear > 2100) {
                throw new InvalidArgumentException('fy_start_year must be a valid year between 2000 and 2100.');
            }
            $year = (int)$rawYear;
            $start = sprintf('%04d-04-01', $year);
            $end = sprintf('%04d-03-01', $year + 1);
            $mode = 'FINANCIAL_YEAR';
        } else {
            $start = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-01');
            $end = $start;
            $mode = 'MONTH';
        }

        $employeeSearch = trim((string)($input['employee_search'] ?? ''));
        if (strlen($employeeSearch) > 100) {
            throw new InvalidArgumentException('employee_search must be at most 100 characters.');
        }
        $page = self::optionalPositiveId($input['page'] ?? 1, 'page') ?? 1;
        $perPage = self::optionalPositiveId($input['per_page'] ?? 25, 'per_page') ?? 25;
        if ($perPage > 100) {
            throw new InvalidArgumentException('per_page must be between 1 and 100.');
        }

        return [
            'mode' => $mode,
            'start_period' => $start,
            'end_period' => $end,
            'employee_id' => self::optionalPositiveId($input['employee_id'] ?? null, 'employee_id'),
            'employee_search' => $employeeSearch,
            'entity_id' => self::optionalPositiveId($input['entity_id'] ?? null, 'entity_id'),
            'location_id' => self::optionalPositiveId($input['location_id'] ?? null, 'location_id'),
            'page' => $page,
            'per_page' => $perPage
        ];
    }

    private function sourceAndFilters(array $filters): array
    {
        $where = [
            "s.payroll_period BETWEEN ? AND ?",
            "p.status = 'LOCKED'",
            "s.status = 'LOCKED'"
        ];
        $params = [$filters['start_period'], $filters['end_period']];

        if ($filters['employee_id'] !== null) {
            $where[] = 's.employee_id = ?';
            $params[] = $filters['employee_id'];
        }
        if ($filters['employee_search'] !== '') {
            $where[] = '(e.emp_code LIKE ? OR CONCAT_WS(\' \', c.f_name, c.l_name) LIKE ?)';
            $search = '%' . $filters['employee_search'] . '%';
            $params[] = $search;
            $params[] = $search;
        }
        if ($filters['entity_id'] !== null) {
            $where[] = 'e.entity_id = ?';
            $params[] = $filters['entity_id'];
        }
        if ($filters['location_id'] !== null) {
            $where[] = 'e.office_location_id = ?';
            $params[] = $filters['location_id'];
        }

        $cte = 'WITH report_source AS (
            SELECT s.id AS snapshot_id, s.payslip_id, s.version_no, s.employee_id,
                   s.payroll_period, s.total_earnings, s.total_deductions,
                   s.net_pay, s.paid_days, s.lop_days, s.calendar_days,
                   s.locked_at, e.emp_code, e.old_emp_code, e.entity_id,
                   e.office_location_id,
                   CONCAT_WS(\' \', c.f_name, c.l_name) AS employee_name,
                   ent.entity_name, loc.name AS location_name,
                   COALESCE(line_totals.salary_earnings, 0.00) AS salary_earnings,
                   COALESCE(line_totals.salary_deductions, 0.00) AS salary_deductions,
                   COALESCE(line_totals.tds_total, 0.00) AS tds_total,
                   COALESCE(line_totals.advance_total, 0.00) AS advance_total,
                   COALESCE(line_totals.variable_earnings, 0.00) AS variable_earnings,
                   COALESCE(line_totals.variable_deductions, 0.00) AS variable_deductions,
                   COALESCE(line_totals.variable_net, 0.00) AS variable_net
            FROM hr_payslip_snapshot s
            JOIN hr_payslip p ON p.id = s.payslip_id
            JOIN tbl_employee e ON e.id = s.employee_id
            JOIN tbl_contact c ON c.id = e.contact_id
            LEFT JOIN tbl_entity ent ON ent.id = e.entity_id
            LEFT JOIN mas_office_location loc ON loc.id = e.office_location_id
            LEFT JOIN (
                SELECT snapshot_id,
                       SUM(CASE WHEN source_type = \'SALARY_COMPONENT\' AND line_type = \'EARNING\' THEN amount ELSE 0 END) AS salary_earnings,
                       SUM(CASE WHEN source_type = \'SALARY_COMPONENT\' AND line_type = \'DEDUCTION\' THEN amount ELSE 0 END) AS salary_deductions,
                       SUM(CASE WHEN source_type = \'TDS\' THEN amount ELSE 0 END) AS tds_total,
                       SUM(CASE WHEN source_type = \'ADVANCE\' THEN amount ELSE 0 END) AS advance_total,
                       SUM(CASE WHEN source_type = \'VARIABLE_COMPONENT\' AND line_type = \'EARNING\' THEN amount ELSE 0 END) AS variable_earnings,
                       SUM(CASE WHEN source_type = \'VARIABLE_COMPONENT\' AND line_type = \'DEDUCTION\' THEN amount ELSE 0 END) AS variable_deductions,
                       SUM(CASE WHEN source_type = \'VARIABLE_COMPONENT\' AND line_type = \'EARNING\' THEN amount
                                WHEN source_type = \'VARIABLE_COMPONENT\' AND line_type = \'DEDUCTION\' THEN -amount
                                ELSE 0 END) AS variable_net
                FROM hr_payslip_snapshot_line
                GROUP BY snapshot_id
            ) line_totals ON line_totals.snapshot_id = s.id
            WHERE ' . implode(' AND ', $where) . '
        )';

        return [$cte, $params];
    }

    private function formatSummary(array $row): array
    {
        foreach ($row as $key => $value) {
            if (str_ends_with($key, '_count') || in_array($key, ['employee_count', 'payroll_count'], true)) {
                $row[$key] = (int)$value;
            }
        }
        return $row;
    }

    private function formatRows(array $rows): array
    {
        foreach ($rows as &$row) {
            foreach ([
                'snapshot_id', 'version_no', 'employee_id', 'entity_id',
                'location_id', 'office_location_id', 'employee_count',
                'payroll_count', 'month_count', 'payslip_id'
            ] as $field) {
                if (array_key_exists($field, $row) && $row[$field] !== null) {
                    $row[$field] = (int)$row[$field];
                }
            }
        }
        unset($row);
        return $rows;
    }

    public function dashboard(array $input): array
    {
        $filters = self::normalizeFilters($input);
        [$cte, $params] = $this->sourceAndFilters($filters);

        $summary = $this->conn->runSingle(
            $cte . ' SELECT COUNT(DISTINCT employee_id) AS employee_count,
                    COUNT(*) AS payroll_count,
                    COUNT(DISTINCT payroll_period) AS month_count,
                    COALESCE(SUM(total_earnings), 0.00) AS total_earnings,
                    COALESCE(SUM(total_deductions), 0.00) AS total_deductions,
                    COALESCE(SUM(net_pay), 0.00) AS net_pay,
                    COALESCE(SUM(tds_total), 0.00) AS tds_total,
                    COALESCE(SUM(advance_total), 0.00) AS advance_total,
                    COALESCE(SUM(variable_earnings), 0.00) AS variable_earnings,
                    COALESCE(SUM(variable_deductions), 0.00) AS variable_deductions,
                    COALESCE(SUM(variable_net), 0.00) AS variable_total,
                    COALESCE(SUM(salary_earnings), 0.00) AS salary_earnings,
                    COALESCE(SUM(salary_deductions), 0.00) AS salary_deductions
             FROM report_source',
            $params
        );

        $monthly = $this->conn->runQuery(
            $cte . ' SELECT payroll_period, COUNT(*) AS payroll_count,
                    SUM(total_earnings) AS total_earnings,
                    SUM(total_deductions) AS total_deductions,
                    SUM(net_pay) AS net_pay,
                    SUM(tds_total) AS tds_total,
                    SUM(advance_total) AS advance_total,
                    SUM(variable_earnings) AS variable_earnings,
                    SUM(variable_deductions) AS variable_deductions,
                    SUM(variable_net) AS variable_total
             FROM report_source
             GROUP BY payroll_period
             ORDER BY payroll_period',
            $params
        );

        $breakdownByEntity = $this->conn->runQuery(
            $cte . ' SELECT entity_id, entity_name, COUNT(DISTINCT employee_id) AS employee_count,
                    COUNT(*) AS payroll_count, SUM(total_earnings) AS total_earnings,
                    SUM(total_deductions) AS total_deductions, SUM(net_pay) AS net_pay,
                    SUM(tds_total) AS tds_total, SUM(advance_total) AS advance_total,
                    SUM(variable_net) AS variable_total
             FROM report_source
             GROUP BY entity_id, entity_name
             ORDER BY total_earnings DESC, entity_name',
            $params
        );

        $breakdownByLocation = $this->conn->runQuery(
            $cte . ' SELECT office_location_id AS location_id, location_name,
                    COUNT(DISTINCT employee_id) AS employee_count,
                    COUNT(*) AS payroll_count, SUM(total_earnings) AS total_earnings,
                    SUM(total_deductions) AS total_deductions, SUM(net_pay) AS net_pay,
                    SUM(tds_total) AS tds_total, SUM(advance_total) AS advance_total,
                    SUM(variable_net) AS variable_total
             FROM report_source
             GROUP BY office_location_id, location_name
             ORDER BY total_earnings DESC, location_name',
            $params
        );

        $employeeTotals = $this->conn->runQuery(
            $cte . ' SELECT employee_id, emp_code, old_emp_code, employee_name,
                    entity_id, entity_name, office_location_id AS location_id,
                    location_name, COUNT(*) AS payroll_count,
                    SUM(total_earnings) AS total_earnings,
                    SUM(total_deductions) AS total_deductions,
                    SUM(net_pay) AS net_pay,
                    SUM(tds_total) AS tds_total,
                    SUM(advance_total) AS advance_total,
                    SUM(variable_earnings) AS variable_earnings,
                    SUM(variable_deductions) AS variable_deductions,
                    SUM(variable_net) AS variable_total
             FROM report_source
             GROUP BY employee_id, emp_code, old_emp_code, employee_name,
                      entity_id, entity_name, office_location_id, location_name
             ORDER BY employee_name, emp_code',
            $params
        );

        $count = $this->conn->runSingle(
            $cte . ' SELECT COUNT(*) AS total FROM report_source',
            $params
        );
        $totalRecords = (int)($count['total'] ?? 0);
        $offset = ($filters['page'] - 1) * $filters['per_page'];
        $records = $this->conn->runQuery(
            $cte . ' SELECT snapshot_id, payslip_id, version_no, employee_id, emp_code, old_emp_code,
                    employee_name, entity_id, entity_name,
                    office_location_id AS location_id, location_name,
                    payroll_period, paid_days, lop_days, calendar_days,
                    total_earnings, total_deductions, net_pay,
                    salary_earnings, salary_deductions, tds_total, advance_total,
                    variable_earnings, variable_deductions, variable_net AS variable_total,
                    locked_at
             FROM report_source
             ORDER BY payroll_period DESC, employee_name, employee_id
             LIMIT ' . (int)$filters['per_page'] . ' OFFSET ' . (int)$offset,
            $params
        );

        $options = [
            'entities' => $this->conn->runQuery(
                'SELECT DISTINCT ent.id AS entity_id, ent.entity_name
                 FROM tbl_entity ent
                 JOIN tbl_employee e ON e.entity_id = ent.id
                 JOIN hr_payslip_snapshot s ON s.employee_id = e.id
                 JOIN hr_payslip p ON p.id = s.payslip_id
                 WHERE p.status = \'LOCKED\' AND s.status = \'LOCKED\'
                 ORDER BY ent.entity_name'
            ),
            'locations' => $this->conn->runQuery(
                'SELECT DISTINCT loc.id AS location_id, loc.name AS location_name
                 FROM mas_office_location loc
                 JOIN tbl_employee e ON e.office_location_id = loc.id
                 JOIN hr_payslip_snapshot s ON s.employee_id = e.id
                 JOIN hr_payslip p ON p.id = s.payslip_id
                 WHERE p.status = \'LOCKED\' AND s.status = \'LOCKED\'
                 ORDER BY loc.name'
            )
        ];

        return [
            'filters' => [
                'mode' => $filters['mode'],
                'start_period' => $filters['start_period'],
                'end_period' => $filters['end_period'],
                'payroll_period' => $filters['start_period'] === $filters['end_period']
                    ? $filters['start_period']
                    : null,
                'employee_id' => $filters['employee_id'],
                'employee_search' => $filters['employee_search'],
                'entity_id' => $filters['entity_id'],
                'location_id' => $filters['location_id']
            ],
            'summary' => $this->formatSummary($summary ?: [
                'employee_count' => 0,
                'payroll_count' => 0,
                'month_count' => 0,
                'total_earnings' => '0.00',
                'total_deductions' => '0.00',
                'net_pay' => '0.00',
                'tds_total' => '0.00',
                'advance_total' => '0.00',
                'variable_earnings' => '0.00',
                'variable_deductions' => '0.00',
                'variable_total' => '0.00',
                'salary_earnings' => '0.00',
                'salary_deductions' => '0.00'
            ]),
            'charts' => [
                'monthly' => $this->formatRows($monthly),
                'by_entity' => $this->formatRows($breakdownByEntity),
                'by_location' => $this->formatRows($breakdownByLocation)
            ],
            'employees' => $this->formatRows($employeeTotals),
            'records' => [
                'page' => $filters['page'],
                'per_page' => $filters['per_page'],
                'total' => $totalRecords,
                'data' => $this->formatRows($records)
            ],
            'options' => [
                'entities' => $this->formatRows($options['entities']),
                'locations' => $this->formatRows($options['locations'])
            ]
        ];
    }
}
