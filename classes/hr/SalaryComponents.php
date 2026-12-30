<?php

// This file is only for getting the data from the database. 
// It does not contain any business logic. All business logic is automatically handled by Procedure
// dump_sal_components.sql 

require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/DbController.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/Logger.php';



// -- Below is the table structure for tbl_salary_components:
// CREATE TABLE tbl_salary_components (
//     id INT AUTO_INCREMENT PRIMARY KEY,
//     employee_id INT NOT NULL,
//     salary_id INT NOT NULL,
//     basic DECIMAL(10, 2) NOT NULL,
//     hra DECIMAL(10, 2) NOT NULL,
//     other_allowances DECIMAL(10, 2) NOT NULL,
//     esi DECIMAL(10, 2) NOT NULL,
//     provident_fund DECIMAL(10, 2) NOT NULL,
//     professional_tax DECIMAL(10, 2) NOT NULL,
//     -- tds DECIMAL(10, 2) NOT NULL, - managed separately 
//     total_deductions DECIMAL(10, 2) NOT NULL, -- advance is excluded 
//     total_earnings DECIMAL(10, 2) NOT NULL,
//     net_salary DECIMAL(10, 2) NOT NULL,
//     effective_from DATE NOT NULL,
//     effective_to DATE DEFAULT NULL,
//     created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
//     created_by INT NOT NULL,
//     updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
//     updated_by INT DEFAULT NULL
// );

class SalaryComponents
{
    private $conn;
    private $logger;

    public function __construct()
    {
        $this->conn = new DBController();
        $config = parse_ini_file($_SERVER['DOCUMENT_ROOT'] . '/app.ini');
        $debugMode = isset($config['generic']['DEBUG_MODE'])
            && in_array(strtolower($config['generic']['DEBUG_MODE']), ['1', 'true'], true);
        $logDir = $_SERVER['DOCUMENT_ROOT'] . '/logs';
        $this->logger = new Logger($debugMode, $logDir);
    }

    private function preferredSalaryRowCondition()
    {
        $salaryIsActive = '(salcom.effective_from <= CURRENT_DATE()
            AND (salcom.effective_to IS NULL OR salcom.effective_to >= CURRENT_DATE()))';
        $candidateIsActive = '(candidate.effective_from <= CURRENT_DATE()
            AND (candidate.effective_to IS NULL OR candidate.effective_to >= CURRENT_DATE()))';

        return "NOT EXISTS (
            SELECT 1
            FROM  tbl_salary_components candidate
            WHERE candidate.employee_id = salcom.employee_id
              AND (
                  ($candidateIsActive AND NOT $salaryIsActive)
                  OR (
                      (($candidateIsActive AND $salaryIsActive)
                       OR (NOT $candidateIsActive AND NOT $salaryIsActive))
                      AND (
                          candidate.effective_from > salcom.effective_from
                          OR (
                              candidate.effective_from = salcom.effective_from
                              AND candidate.id > salcom.id
                          )
                      )
                  )
              )
        )";
    }

    private function getSalaryComponentsQuery()
    {
        return "SELECT 
                salcom.id AS salary_component_id,
                emp.emp_code AS employee_code,
                emp.id AS employee_id,
                concat(cont.f_name, ' ', cont.l_name) AS employee_name,
                sal.gross as gross_salary,
                salcom.basic AS basic_salary,
                salcom.hra AS hra,
                salcom.other_allowances AS other_allowances,
                salcom.esi AS esi,
                salcom.provident_fund AS provident_fund,
                salcom.professional_tax AS professional_tax,
                salcom.total_deductions AS total_deductions,
                salcom.total_earnings AS total_earnings,
                salcom.net_salary AS net_salary,
                salcom.effective_from AS effective_from,
                salcom.effective_to AS effective_to,
                salcom.created_at AS created_at,
                salcom.updated_at AS updated_at,
                concat(creator_contact.f_name, ' ', creator_contact.l_name) AS created_by,
                concat(updater_contact.f_name, ' ', updater_contact.l_name) AS updated_by

                FROM tbl_salary_components salcom
                JOIN tbl_salary sal ON sal.id = salcom.salary_id
                JOIN tbl_employee emp ON emp.id = salcom.employee_id
                JOIN tbl_contact cont ON cont.id = emp.contact_id

                LEFT JOIN tbl_users creator
                    ON creator.id = salcom.created_by

                LEFT JOIN tbl_contact creator_contact
                    ON creator_contact.id = creator.contact_id

                LEFT JOIN tbl_users updater
                    ON updater.id = salcom.updated_by

                LEFT JOIN tbl_contact updater_contact
                ON updater_contact.id = updater.contact_id";
    }

    public function getPaginatedSalaryComponents($limit, $offset, $module, $username) {
        
        $limit = max(1, min(100, (int) $limit));
        $offset = max(0, (int) $offset);
        $query = $this->getSalaryComponentsQuery() . ' WHERE ' . $this->preferredSalaryRowCondition() . ' '
            . " ORDER BY salcom.effective_from DESC, salcom.id DESC LIMIT $limit OFFSET $offset";
        $params = [];
        $this->logger->logQuery($query, $params, 'classes', $module, $username);
        return $this->conn->runQuery($query, $params);
    }

    public function getSalaryComponentsCount($module, $username) {
        $query = "SELECT COUNT(*) AS total_count
            FROM tbl_salary_components salcom
            WHERE " . $this->preferredSalaryRowCondition();
        $params = [];
        $this->logger->logQuery($query, $params, 'classes', $module, $username);
        $result = $this->conn->runQuery($query, $params);
        return isset($result[0]['total_count']) ? (int)$result[0]['total_count'] : 0;
    }

    public function getSalaryComponentsByEmployeeId($employeeId, $module, $username) {
        $query = $this->getSalaryComponentsQuery() . ' WHERE salcom.employee_id = :employee_id 
              ORDER BY salcom.effective_from DESC, salcom.id DESC';
        $params = [':employee_id' => $employeeId];
        $this->logger->logQuery($query, $params, 'classes', $module, $username);
        return $this->conn->runQuery($query, $params);
    }

    public function getActiveSalaryComponentsByEmployeeId($employeeId, $module, $username) {
        $query = $this->getSalaryComponentsQuery() . ' WHERE salcom.employee_id = :employee_id AND ' . $this->preferredSalaryRowCondition() . ' '
            . " AND salcom.effective_from <= CURRENT_DATE() AND (salcom.effective_to IS NULL OR salcom.effective_to >= CURRENT_DATE()) "
            . " ORDER BY salcom.effective_from DESC, salcom.id DESC LIMIT 1";
        $params = [':employee_id' => $employeeId];
        $this->logger->logQuery($query, $params, 'classes', $module, $username);
        return $this->conn->runQuery($query, $params);
    }

    public function normalizeAuditFilters(array $filters)
    {
        $normalized = [];
        foreach (['employee_id', 'salary_component_id', 'action', 'from_date', 'to_date'] as $field) {
            if (array_key_exists($field, $filters) && is_array($filters[$field])) {
                throw new InvalidArgumentException($field . ' must be a single value.');
            }
        }
        foreach (['employee_id', 'salary_component_id'] as $field) {
            if (isset($filters[$field]) && trim((string)$filters[$field]) !== '') {
                $value = trim((string)$filters[$field]);
                if (!ctype_digit($value) || (int)$value < 1) {
                    throw new InvalidArgumentException($field . ' must be a positive integer.');
                }
                $normalized[$field] = (int)$value;
            }
        }

        if (isset($filters['action']) && trim((string)$filters['action']) !== '') {
            $action = strtoupper(trim((string)$filters['action']));
            if (!in_array($action, ['CREATED', 'PERIOD_CLOSED'], true)) {
                throw new InvalidArgumentException('action must be CREATED or PERIOD_CLOSED.');
            }
            $normalized['action'] = $action;
        }

        foreach (['from_date' => 'from_date', 'to_date' => 'to_date'] as $field => $label) {
            if (isset($filters[$field]) && trim((string)$filters[$field]) !== '') {
                $value = trim((string)$filters[$field]);
                $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
                if (!$date || $date->format('Y-m-d') !== $value) {
                    throw new InvalidArgumentException($label . ' must be in YYYY-MM-DD format.');
                }
                $normalized[$field] = $value;
            }
        }
        if (isset($normalized['from_date'], $normalized['to_date'])
            && $normalized['from_date'] > $normalized['to_date']) {
            throw new InvalidArgumentException('from_date cannot be after to_date.');
        }

        return $normalized;
    }

    private function salaryComponentAuditWhere(array $filters)
    {
        $conditions = [];
        $params = [];
        foreach ([
            'employee_id' => 'audit.employee_id',
            'salary_component_id' => 'audit.salary_component_id',
            'action' => 'audit.action',
        ] as $field => $column) {
            if (isset($filters[$field])) {
                $conditions[] = $column . ' = ?';
                $params[] = $filters[$field];
            }
        }
        if (isset($filters['from_date'])) {
            $conditions[] = 'audit.changed_at >= ?';
            $params[] = $filters['from_date'] . ' 00:00:00';
        }
        if (isset($filters['to_date'])) {
            $conditions[] = 'audit.changed_at < DATE_ADD(?, INTERVAL 1 DAY)';
            $params[] = $filters['to_date'];
        }

        return [
            'where' => $conditions ? ' WHERE ' . implode(' AND ', $conditions) : '',
            'params' => $params,
        ];
    }

    private function salaryComponentAuditFrom()
    {
        return " FROM hr_salary_component_audit audit
                 JOIN tbl_employee emp ON emp.id = audit.employee_id
                 JOIN tbl_contact employee_contact ON employee_contact.id = emp.contact_id
                 LEFT JOIN tbl_users actor ON actor.id = audit.changed_by
                 LEFT JOIN tbl_contact actor_contact ON actor_contact.id = actor.contact_id";
    }

    public function getPaginatedSalaryComponentAudit($limit, $offset, array $filters, $module, $username)
    {
        $limit = max(1, min(100, (int)$limit));
        $offset = max(0, (int)$offset);
        $filter = $this->salaryComponentAuditWhere($filters);
        $query = "SELECT
                    audit.id,
                    audit.salary_component_id,
                    audit.employee_id,
                    emp.emp_code AS employee_code,
                    CONCAT(employee_contact.f_name, ' ', employee_contact.l_name) AS employee_name,
                    audit.salary_id,
                    audit.action,
                    audit.old_values,
                    audit.new_values,
                    audit.changed_fields,
                    TRIM(CONCAT_WS(' ', actor_contact.f_name, actor_contact.l_name)) AS updated_by,
                    audit.changed_at
                 " . $this->salaryComponentAuditFrom()
            . $filter['where']
            . " ORDER BY audit.changed_at DESC, audit.id DESC LIMIT $limit OFFSET $offset";
        $this->logger->logQuery($query, $filter['params'], 'classes', $module, $username);
        $rows = $this->conn->runQuery($query, $filter['params']);
        foreach ($rows as &$row) {
            foreach (['old_values', 'new_values', 'changed_fields'] as $field) {
                if ($row[$field] !== null && is_string($row[$field])) {
                    $row[$field] = json_decode($row[$field], true, 512, JSON_THROW_ON_ERROR);
                }
            }
        }
        unset($row);
        return $rows;
    }

    public function getSalaryComponentAuditCount(array $filters, $module, $username)
    {
        $filter = $this->salaryComponentAuditWhere($filters);
        $query = 'SELECT COUNT(*) AS total_count' . $this->salaryComponentAuditFrom() . $filter['where'];
        $this->logger->logQuery($query, $filter['params'], 'classes', $module, $username);
        $result = $this->conn->runQuery($query, $filter['params']);
        return isset($result[0]['total_count']) ? (int)$result[0]['total_count'] : 0;
    }


}
