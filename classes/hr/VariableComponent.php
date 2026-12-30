<?php

require_once __DIR__ . '/../DbController.php';
require_once __DIR__ . '/payslips/PayrollInputGuard.php';

class VariableComponentConflictException extends RuntimeException {}
class VariableComponentNotFoundException extends RuntimeException {}

class VariableComponent
{
    private $conn;

    public function __construct($connection = null)
    {
        $this->conn = $connection ?: new DBController();
        $this->conn->runQuery("SET time_zone = '+00:00'");
    }

    public static function id($value, $name)
    {
        if ((!is_int($value) && !is_string($value)) || !preg_match('/^[1-9][0-9]{0,17}$/D', (string)$value)) {
            throw new InvalidArgumentException("$name must be a positive integer.");
        }
        return (int)$value;
    }

    public static function period($value, $name = 'payroll_period')
    {
        $value = is_string($value) ? trim($value) : '';
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (!$date || $date->format('Y-m-d') !== $value || $date->format('d') !== '01') {
            throw new InvalidArgumentException("$name must be the first day of a month (YYYY-MM-01).");
        }
        return $value;
    }

    public static function amount($value, $name = 'amount', $scale = 2)
    {
        if (is_bool($value) || !is_scalar($value)) {
            throw new InvalidArgumentException("$name must be a non-negative number.");
        }
        $value = trim((string)$value);
        if (!preg_match('/^(?:0|[1-9]\d{0,9})(?:\.\d{1,' . $scale . '})?$/D', $value)) {
            throw new InvalidArgumentException("$name must be non-negative with at most $scale decimal places and 10 integer digits.");
        }
        $parts = explode('.', $value, 2);
        return $parts[0] . '.' . str_pad($parts[1] ?? '', $scale, '0');
    }

    private function text($value, $name, $max)
    {
        if (!is_string($value) || trim($value) === '' || mb_strlen(trim($value)) > $max) {
            throw new InvalidArgumentException("$name is required and must be at most $max characters.");
        }
        return trim($value);
    }

    private function transaction(callable $fn)
    {
        $this->conn->beginTrans();
        try {
            $result = $fn();
            $this->conn->commitTrans();
            return $result;
        } catch (Throwable $e) {
            $this->conn->rollbackTrans();
            throw $e;
        }
    }

    private function withPayrollLocks(array $employeeIds, callable $fn)
    {
        $ids = array_values(array_unique(array_map('intval', $employeeIds)));
        sort($ids, SORT_NUMERIC);
        $locks = [];
        try {
            foreach ($ids as $employeeId) {
                $locks[] = PayrollInputGuard::acquireEmployeeLock($this->conn, $employeeId);
            }
            return $fn(array_fill_keys($ids, true));
        } finally {
            foreach (array_reverse($locks) as $lock) {
                PayrollInputGuard::releaseEmployeeLock($this->conn, $lock);
            }
        }
    }

    private function withPayrollTransaction(array $employeeIds, callable $fn)
    {
        return $this->withPayrollLocks($employeeIds, function ($guarded) use ($fn) {
            return $this->transaction(function () use ($fn, $guarded) {
                return $fn($guarded);
            });
        });
    }

    private function candidateEmployeeIds($componentId, $period, $ids = null, $fromPeriod = false)
    {
        $query = 'SELECT DISTINCT i.employee_id FROM hr_variable_component_item i
                  JOIN hr_variable_component_month m ON m.id = i.component_month_id
                  WHERE m.component_id = ? AND m.payroll_period ' . ($fromPeriod ? '>=' : '=') . ' ?
                    AND i.removed_at IS NULL';
        $params = [$componentId, $period];
        if ($ids !== null) {
            $query .= ' AND i.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            $params = array_merge($params, $ids);
        }
        return array_column($this->conn->runQuery($query, $params), 'employee_id');
    }

    private function payslipError($period)
    {
        return 'Unlock the employee payslip for ' . $period . ' before changing variable components.';
    }

    private function insertId()
    {
        $row = $this->conn->runSingle('SELECT LAST_INSERT_ID() AS id');
        return (int)$row['id'];
    }

    private function audit($componentId, $monthId, $itemId, $settingId, $batchId, $operationId, $action, $before, $after, $reason, $userId)
    {
        $this->conn->runQuery(
            'INSERT INTO hr_variable_component_event
             (component_id, component_month_id, item_id, setting_id, import_batch_id, operation_id, action, before_values, after_values, reason, acted_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$componentId, $monthId, $itemId, $settingId, $batchId, $operationId, $action,
             $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR),
             $after === null ? null : json_encode($after, JSON_THROW_ON_ERROR), $reason, $userId]
        );
    }

    private function component($id, $forUpdate = false)
    {
        $row = $this->conn->runSingle('SELECT * FROM hr_variable_component WHERE id = ?' . ($forUpdate ? ' FOR UPDATE' : ''), [self::id($id, 'component_id')]);
        if (!$row) {
            throw new VariableComponentNotFoundException('Variable component not found.');
        }
        return $row;
    }

    private function month($componentId, $period, $create, $userId = null)
    {
        if ($create) {
            $this->conn->runQuery(
                'INSERT INTO hr_variable_component_month (component_id, payroll_period, created_by)
                 VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE id = id',
                [$componentId, $period, $userId]
            );
        }
        $row = $this->conn->runSingle(
            'SELECT * FROM hr_variable_component_month WHERE component_id = ? AND payroll_period = ? FOR UPDATE',
            [$componentId, $period]
        );
        if (!$row) {
            throw new VariableComponentNotFoundException('No entries exist for this component and payroll month.');
        }
        return $row;
    }

    private function settingForMonth(array $month)
    {
        if ($month['frozen_setting_id'] !== null) {
            $setting = $this->conn->runSingle('SELECT * FROM hr_variable_component_setting WHERE id = ?', [$month['frozen_setting_id']]);
        } else {
            $setting = $this->conn->runSingle(
                'SELECT * FROM hr_variable_component_setting WHERE component_id = ? AND effective_from_period <= ? ORDER BY effective_from_period DESC LIMIT 1',
                [$month['component_id'], $month['payroll_period']]
            );
        }
        if (!$setting) {
            throw new VariableComponentConflictException('No component settings apply to this payroll month.');
        }
        return $setting;
    }

    public function listComponents()
    {
        return $this->conn->runQuery('SELECT * FROM hr_variable_component ORDER BY name, id');
    }

    public function createComponent(array $input, $userId)
    {
        $code = strtoupper($this->text($input['code'] ?? null, 'code', 64));
        if (!preg_match('/^[A-Z][A-Z0-9_]*$/D', $code)) {
            throw new InvalidArgumentException('code must contain only letters, numbers and underscores, beginning with a letter.');
        }
        $name = $this->text($input['name'] ?? null, 'name', 150);
        $kind = strtoupper((string)($input['kind'] ?? ''));
        if (!in_array($kind, ['EARNING', 'DEDUCTION'], true)) {
            throw new InvalidArgumentException('kind must be EARNING or DEDUCTION.');
        }
        return $this->transaction(function () use ($code, $name, $kind, $userId) {
            if ($this->conn->runSingle('SELECT id FROM hr_variable_component WHERE code = ? FOR UPDATE', [$code])) {
                throw new VariableComponentConflictException('A component with this code already exists.');
            }
            $this->conn->runQuery('INSERT INTO hr_variable_component (code, name, kind, created_by) VALUES (?, ?, ?, ?)', [$code, $name, $kind, $userId]);
            $id = $this->insertId();
            $row = $this->component($id);
            $this->audit($id, null, null, null, null, null, 'CREATE', null, $row, null, $userId);
            return $row;
        });
    }

    public function updateComponent($id, array $input, $userId)
    {
        return $this->transaction(function () use ($id, $input, $userId) {
            $before = $this->component($id, true);
            $name = array_key_exists('name', $input) ? $this->text($input['name'], 'name', 150) : $before['name'];
            $active = $input['active'] ?? $before['active'];
            if (!in_array($active, [0, 1, '0', '1', true, false], true)) {
                throw new InvalidArgumentException('active must be true or false.');
            }
            $this->conn->runQuery('UPDATE hr_variable_component SET name = ?, active = ?, updated_by = ? WHERE id = ?', [$name, (int)$active, $userId, $id]);
            $after = $this->component($id);
            $this->audit($id, null, null, null, null, null, 'EDIT', $before, $after, null, $userId);
            return $after;
        });
    }

    public function settings($componentId)
    {
        $this->component($componentId);
        return $this->conn->runQuery('SELECT * FROM hr_variable_component_setting WHERE component_id = ? ORDER BY effective_from_period DESC', [$componentId]);
    }

    public function history($itemId)
    {
        $itemId = self::id($itemId, 'item_id');
        if (!$this->conn->runSingle('SELECT id FROM hr_variable_component_item WHERE id = ?', [$itemId])) {
            throw new VariableComponentNotFoundException('Variable component entry not found.');
        }
        return $this->conn->runQuery(
            "SELECT event.id, event.action, event.before_values, event.after_values,
                    event.reason, event.operation_id, event.acted_by AS acted_by_id,
                    TRIM(CONCAT_WS(' ', actor_contact.f_name, actor_contact.l_name)) AS acted_by,
                    event.acted_at
             FROM hr_variable_component_event event
             LEFT JOIN tbl_users actor ON actor.id = event.acted_by
             LEFT JOIN tbl_contact actor_contact ON actor_contact.id = actor.contact_id
             WHERE event.item_id = ?
             ORDER BY event.id DESC",
            [$itemId]
        );
    }

    private function rule(array $input, $name, $kind)
    {
        $rule = $input[$name] ?? ['enabled' => false];
        if (!is_array($rule) || !array_key_exists('enabled', $rule) || !in_array($rule['enabled'], [true, false, 0, 1, '0', '1'], true)) {
            throw new InvalidArgumentException("$name.enabled must be true or false.");
        }
        if (!(bool)$rule['enabled']) {
            if (!empty($rule['mode']) || (isset($rule['value']) && $rule['value'] !== '')) {
                throw new InvalidArgumentException("Disabled $name must not have a mode or value.");
            }
            return [0, null, null];
        }
        if ($kind === 'DEDUCTION') {
            throw new InvalidArgumentException('PF and ESI cannot be enabled for deduction components.');
        }
        $mode = strtoupper((string)($rule['mode'] ?? ''));
        if (!in_array($mode, ['FIXED', 'PERCENTAGE'], true)) {
            throw new InvalidArgumentException("$name.mode must be FIXED or PERCENTAGE.");
        }
        $value = self::amount($rule['value'] ?? null, "$name.value", $mode === 'FIXED' ? 2 : 4);
        if ($mode === 'PERCENTAGE' && (float)$value > 100) {
            throw new InvalidArgumentException("$name percentage cannot exceed 100.");
        }
        return [1, $mode, $value];
    }

    public function createSetting($componentId, array $input, $userId)
    {
        $componentId = self::id($componentId, 'component_id');
        $period = self::period($input['effective_from_period'] ?? null, 'effective_from_period');
        return $this->withPayrollTransaction($this->candidateEmployeeIds($componentId, $period, null, true), function ($guarded) use ($componentId, $input, $userId, $period) {
            $component = $this->component($componentId, true);
            $reason = $input['change_reason'] ?? null;
            if (($reason === null || (is_string($reason) && trim($reason) === ''))
                && !$this->conn->runSingle('SELECT id FROM hr_variable_component_setting WHERE component_id = ? LIMIT 1', [$componentId])) {
                $reason = 'Initial version';
            }
            $reason = $this->text($reason, 'change_reason', 1000);
            $pf = $this->rule($input, 'pf', $component['kind']);
            $esi = $this->rule($input, 'esi', $component['kind']);
            if ($this->conn->runSingle('SELECT id FROM hr_variable_component_setting WHERE component_id = ? AND effective_from_period = ?', [$componentId, $period])) {
                throw new VariableComponentConflictException('Settings already exist for this effective month.');
            }
            $next = $this->conn->runSingle('SELECT MIN(effective_from_period) AS period FROM hr_variable_component_setting WHERE component_id = ? AND effective_from_period > ?', [$componentId, $period]);
            $sql = 'SELECT payroll_period FROM hr_variable_component_month WHERE component_id = ? AND frozen_setting_id IS NOT NULL AND payroll_period >= ?';
            $params = [$componentId, $period];
            if ($next['period'] !== null) {
                $sql .= ' AND payroll_period < ?';
                $params[] = $next['period'];
            }
            $frozen = $this->conn->runQuery($sql . ' ORDER BY payroll_period', $params);
            if ($frozen) {
                throw new VariableComponentConflictException('Settings would affect frozen payroll months: ' . implode(', ', array_column($frozen, 'payroll_period')) . '. Choose another effective month.');
            }
            $affectedSql = "SELECT i.employee_id, m.payroll_period FROM hr_variable_component_item i
                            JOIN hr_variable_component_month m ON m.id = i.component_month_id
                            WHERE m.component_id = ? AND m.payroll_period >= ?
                              AND i.removed_at IS NULL AND i.status = 'OPEN'";
            $affectedParams = [$componentId, $period];
            if ($next['period'] !== null) {
                $affectedSql .= ' AND m.payroll_period < ?';
                $affectedParams[] = $next['period'];
            }
            $affected = $this->conn->runQuery($affectedSql . ' ORDER BY m.payroll_period, i.employee_id', $affectedParams);
            foreach ($affected as $item) {
                if (!isset($guarded[(int)$item['employee_id']])) {
                    throw new VariableComponentConflictException('The component roster changed; refresh and retry.');
                }
                PayrollInputGuard::assertMonthOpen($this->conn, (int)$item['employee_id'], $item['payroll_period'], 'variable components');
            }
            $this->conn->runQuery(
                'INSERT INTO hr_variable_component_setting (component_id, effective_from_period, pf_enabled, pf_mode, pf_value, esi_enabled, esi_mode, esi_value, change_reason, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                array_merge([$componentId, $period], $pf, $esi, [$reason, $userId])
            );
            $id = $this->insertId();
            $row = $this->conn->runSingle('SELECT * FROM hr_variable_component_setting WHERE id = ?', [$id]);
            $this->audit($componentId, null, null, $id, null, null, 'SETTING_CREATE', null, $row, $reason, $userId);
            return $row;
        });
    }

    public function addEntries($componentId, $period, array $entries, $userId)
    {
        $componentId = self::id($componentId, 'component_id');
        $period = self::period($period);
        if (!$entries || count($entries) > 5000) {
            throw new InvalidArgumentException('Provide between 1 and 5000 entries.');
        }
        $employeeIds = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                throw new InvalidArgumentException('Each entry must contain an employee_id and optional source_period.');
            }
            $employeeIds[] = self::id($entry['employee_id'] ?? null, 'employee_id');
            self::period($entry['source_period'] ?? $period, 'source_period');
        }
        return $this->withPayrollTransaction($employeeIds, function () use ($componentId, $period, $entries, $userId) {
            $component = $this->component($componentId, true);
            if (!(int)$component['active']) {
                throw new VariableComponentConflictException('Inactive components cannot be assigned to new entries.');
            }
            $month = $this->month($componentId, $period, true, $userId);
            $results = [];
            foreach ($entries as $entry) {
                if (!is_array($entry)) {
                    throw new InvalidArgumentException('Each entry must contain an employee_id and optional source_period.');
                }
                $employeeId = self::id($entry['employee_id'] ?? null, 'employee_id');
                $sourcePeriod = self::period($entry['source_period'] ?? $period, 'source_period');
                if (in_array($component['code'], ['ARREARS', 'ARR'], true) && $sourcePeriod > $period) {
                    throw new InvalidArgumentException('An arrear source month cannot be after its payroll month.');
                }
                if (!$this->conn->runSingle('SELECT id FROM tbl_employee WHERE id = ?', [$employeeId])) {
                    throw new VariableComponentNotFoundException("Employee $employeeId was not found.");
                }
                $existing = $this->conn->runSingle('SELECT * FROM hr_variable_component_item WHERE component_month_id = ? AND employee_id = ? AND source_period = ? FOR UPDATE', [$month['id'], $employeeId, $sourcePeriod]);
                if ($existing && $existing['removed_at'] === null) {
                    $results[] = ['item_id' => (int)$existing['id'], 'result' => 'EXISTS'];
                    continue;
                }
                if (PayrollInputGuard::isMonthLocked($this->conn, $employeeId, $period)) {
                    $results[] = ['employee_id' => $employeeId, 'source_period' => $sourcePeriod, 'result' => 'SKIPPED', 'error' => $this->payslipError($period)];
                    continue;
                }
                if ($existing) {
                    $this->conn->runQuery("UPDATE hr_variable_component_item SET removed_at = NULL, removed_by = NULL, amount = NULL, source = 'MANUAL', version = version + 1, updated_by = ? WHERE id = ?", [$userId, $existing['id']]);
                    $id = $existing['id'];
                    $action = 'REACTIVATE';
                } else {
                    $this->conn->runQuery('INSERT INTO hr_variable_component_item (component_month_id, employee_id, source_period, created_by) VALUES (?, ?, ?, ?)', [$month['id'], $employeeId, $sourcePeriod, $userId]);
                    $id = $this->insertId();
                    $action = 'CREATE';
                }
                $after = $this->conn->runSingle('SELECT * FROM hr_variable_component_item WHERE id = ?', [$id]);
                $this->audit($componentId, $month['id'], $id, null, null, null, $action, $existing ?: null, $after, null, $userId);
                $results[] = ['item_id' => (int)$id, 'result' => $action];
            }
            return $results;
        });
    }

    private function itemForUpdate($id)
    {
        $row = $this->conn->runSingle('SELECT i.*, m.component_id, m.payroll_period FROM hr_variable_component_item i JOIN hr_variable_component_month m ON m.id = i.component_month_id WHERE i.id = ? FOR UPDATE', [self::id($id, 'item_id')]);
        if (!$row || $row['removed_at'] !== null) {
            throw new VariableComponentNotFoundException('Variable component entry not found.');
        }
        return $row;
    }

    public function changeEntry($id, $version, $amount, $remove, $userId)
    {
        $id = self::id($id, 'item_id');
        $version = self::id($version, 'version');
        if (!$remove) {
            $amount = self::amount($amount);
        }
        $item = $this->conn->runSingle('SELECT i.employee_id, m.payroll_period FROM hr_variable_component_item i JOIN hr_variable_component_month m ON m.id = i.component_month_id WHERE i.id = ?', [$id]);
        if (!$item) {
            throw new VariableComponentNotFoundException('Variable component entry not found.');
        }
        return $this->withPayrollTransaction([(int)$item['employee_id']], function () use ($id, $version, $amount, $remove, $userId, $item) {
            PayrollInputGuard::assertMonthOpen($this->conn, (int)$item['employee_id'], $item['payroll_period'], 'variable components');
            $reference = $this->conn->runSingle('SELECT m.component_id FROM hr_variable_component_item i JOIN hr_variable_component_month m ON m.id = i.component_month_id WHERE i.id = ?', [self::id($id, 'item_id')]);
            if (!$reference) {
                throw new VariableComponentNotFoundException('Variable component entry not found.');
            }
            $this->component($reference['component_id'], true);
            $before = $this->itemForUpdate($id);
            if ($before['status'] !== 'OPEN' || (int)$before['version'] !== $version) {
                throw new VariableComponentConflictException('Entry is locked or has changed; refresh and try again.');
            }
            if ($remove) {
                $this->conn->runQuery('UPDATE hr_variable_component_item SET removed_at = UTC_TIMESTAMP(), removed_by = ?, version = version + 1, updated_by = ? WHERE id = ?', [$userId, $userId, $id]);
            } else {
                $this->conn->runQuery("UPDATE hr_variable_component_item SET amount = ?, source = 'MANUAL', version = version + 1, updated_by = ? WHERE id = ?", [$amount, $userId, $id]);
            }
            $after = $this->conn->runSingle('SELECT * FROM hr_variable_component_item WHERE id = ?', [$id]);
            $this->audit($before['component_id'], $before['component_month_id'], $id, null, null, null, $remove ? 'REMOVE' : 'EDIT', $before, $after, null, $userId);
            return $after;
        });
    }

    public function listEntries(array $filters = [], $paginate = true)
    {
        $where = ['i.removed_at IS NULL'];
        $params = [];
        foreach (['component_id' => 'm.component_id', 'employee_id' => 'i.employee_id'] as $name => $column) {
            if (isset($filters[$name]) && $filters[$name] !== '') {
                $where[] = "$column = ?";
                $params[] = self::id($filters[$name], $name);
            }
        }
        foreach (['payroll_period' => '=', 'from_period' => '>=', 'to_period' => '<='] as $name => $operator) {
            if (isset($filters[$name]) && $filters[$name] !== '') {
                $where[] = "m.payroll_period $operator ?";
                $params[] = self::period($filters[$name], $name);
            }
        }
        if (!empty($filters['from_period']) && !empty($filters['to_period']) && $filters['from_period'] > $filters['to_period']) {
            throw new InvalidArgumentException('from_period must not be later than to_period.');
        }
        if (!empty($filters['status'])) {
            $status = strtoupper((string)$filters['status']);
            if (!in_array($status, ['OPEN', 'LOCKED'], true)) {
                throw new InvalidArgumentException('status must be OPEN or LOCKED.');
            }
            $where[] = 'i.status = ?';
            $params[] = $status;
        }
        if (isset($filters['entity_ids']) && $filters['entity_ids'] !== '') {
            $ids = is_array($filters['entity_ids']) ? $filters['entity_ids'] : explode(',', (string)$filters['entity_ids']);
            if (!$ids || count($ids) > 100) {
                throw new InvalidArgumentException('Provide up to 100 entity IDs.');
            }
            $ids = array_map(function ($id) { return self::id($id, 'entity_id'); }, $ids);
            $where[] = 'COALESCE(i.entity_id_snapshot, e.entity_id) IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            $params = array_merge($params, $ids);
        }
        if (isset($filters['search']) && $filters['search'] !== '') {
            $search = $this->text($filters['search'], 'search', 150);
            $where[] = "(e.emp_code LIKE ? OR CONCAT_WS(' ', c.f_name, c.l_name) LIKE ?)";
            $params[] = '%' . $search . '%';
            $params[] = '%' . $search . '%';
        }
        $from = " FROM hr_variable_component_item i
                  JOIN hr_variable_component_month m ON m.id = i.component_month_id
                  JOIN hr_variable_component vc ON vc.id = m.component_id
                  JOIN tbl_employee e ON e.id = i.employee_id
                  LEFT JOIN tbl_contact c ON c.id = e.contact_id
                  LEFT JOIN tbl_entity ent ON ent.id = COALESCE(i.entity_id_snapshot, e.entity_id)
                  LEFT JOIN hr_payslip p ON p.employee_id = i.employee_id AND p.payroll_period = m.payroll_period
                  LEFT JOIN hr_variable_component_setting s ON s.id = COALESCE(i.setting_id_snapshot, m.frozen_setting_id,
                    (SELECT s2.id FROM hr_variable_component_setting s2 WHERE s2.component_id = m.component_id AND s2.effective_from_period <= m.payroll_period ORDER BY s2.effective_from_period DESC LIMIT 1))
                  WHERE " . implode(' AND ', $where);
        $count = $this->conn->runSingle('SELECT COUNT(*) AS total' . $from, $params);
        $sql = "SELECT i.*, m.component_id, m.payroll_period, vc.code AS component_code,
                COALESCE(i.component_name_snapshot, vc.name) AS component_name,
                COALESCE(i.kind_snapshot, vc.kind) AS kind, e.emp_code,
                CONCAT_WS(' ', c.f_name, c.l_name) AS employee_name,
                COALESCE(i.entity_id_snapshot, e.entity_id) AS entity_id, ent.entity_name,
                s.effective_from_period AS setting_effective_period, s.pf_enabled, s.pf_mode, s.pf_value,
                s.esi_enabled, s.esi_mode, s.esi_value,
                CASE WHEN p.status = 'LOCKED' THEN 1 ELSE 0 END AS payslip_locked,
                CASE WHEN i.status = 'LOCKED' THEN ROUND(i.pf_amount, 0)
                     WHEN i.amount IS NULL OR s.id IS NULL THEN NULL
                     WHEN i.amount = 0 OR s.pf_enabled = 0 THEN ROUND(0, 0)
                     WHEN s.pf_mode = 'FIXED' THEN ROUND(s.pf_value, 0)
                     ELSE ROUND(i.amount * s.pf_value / 100, 0) END AS displayed_pf_amount,
                CASE WHEN i.status = 'LOCKED' THEN ROUND(i.esi_amount, 0)
                     WHEN i.amount IS NULL OR s.id IS NULL THEN NULL
                     WHEN i.amount = 0 OR s.esi_enabled = 0 THEN ROUND(0, 0)
                     WHEN s.esi_mode = 'FIXED' THEN ROUND(s.esi_value, 0)
                     ELSE ROUND(i.amount * s.esi_value / 100, 0) END AS displayed_esi_amount"
                . $from . ' ORDER BY m.payroll_period DESC, e.emp_code, vc.code, i.source_period, i.id';
        if ($paginate) {
            $page = self::id($filters['page'] ?? 1, 'page');
            $limit = self::id($filters['limit'] ?? 50, 'limit');
            if ($limit > 200) {
                throw new InvalidArgumentException('limit cannot exceed 200.');
            }
            $sql .= ' LIMIT ' . (int)$limit . ' OFFSET ' . (int)(($page - 1) * $limit);
        }
        $rows = $this->conn->runQuery($sql, $params);
        foreach ($rows as &$row) {
            $row['payslip_locked'] = (bool)$row['payslip_locked'];
        }
        unset($row);
        return ['total' => (int)$count['total'], 'data' => $rows];
    }

    private function calculate($amount, array $setting, $name)
    {
        if (!(int)$setting[$name . '_enabled'] || $amount === '0.00') {
            return '0.00';
        }
        if ($setting[$name . '_mode'] === 'FIXED') {
            $row = $this->conn->runSingle(
                'SELECT ROUND(CAST(? AS DECIMAL(12,2)), 0) AS amount',
                [$setting[$name . '_value']]
            );
        } else {
            $row = $this->conn->runSingle(
                'SELECT ROUND(CAST(? AS DECIMAL(12,2)) * CAST(? AS DECIMAL(14,4)) / 100, 0) AS amount',
                [$amount, $setting[$name . '_value']]
            );
        }
        return self::amount($row['amount'], $name . ' deduction');
    }

    public function lockEntries($componentId, $period, $itemIds, $userId)
    {
        $componentId = self::id($componentId, 'component_id');
        $period = self::period($period);
        if ($itemIds !== null && (!is_array($itemIds) || !$itemIds || count($itemIds) > 5000)) {
            throw new InvalidArgumentException('item_ids must be a non-empty array of at most 5000 IDs.');
        }
        $ids = $itemIds === null ? null : array_values(array_unique(array_map(function ($id) { return self::id($id, 'item_id'); }, $itemIds)));
        return $this->withPayrollTransaction($this->candidateEmployeeIds($componentId, $period, $ids), function ($guarded) use ($componentId, $period, $ids, $userId) {
            $component = $this->component($componentId, true);
            $month = $this->month($componentId, $period, false);
            $setting = $this->settingForMonth($month);
            $sql = 'SELECT i.*, e.entity_id FROM hr_variable_component_item i JOIN tbl_employee e ON e.id = i.employee_id WHERE i.component_month_id = ? AND i.removed_at IS NULL';
            $params = [$month['id']];
            if ($ids !== null) {
                $sql .= ' AND i.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
                $params = array_merge($params, $ids);
            } else {
                $sql .= " AND i.status = 'OPEN'";
            }
            $items = $this->conn->runQuery($sql . ' ORDER BY i.id FOR UPDATE', $params);
            if ($ids !== null && count($items) !== count($ids)) {
                throw new VariableComponentConflictException('Some selected entries no longer exist in this component and month.');
            }
            $locked = [];
            $skipped = [];
            $warnings = [];
            $operationId = $this->uuid();
            foreach ($items as $item) {
                if (!isset($guarded[(int)$item['employee_id']])) {
                    $skipped[] = ['item_id' => (int)$item['id'], 'employee_id' => (int)$item['employee_id'], 'error' => 'The component roster changed; refresh and retry.'];
                    continue;
                }
                if (PayrollInputGuard::isMonthLocked($this->conn, (int)$item['employee_id'], $period)) {
                    $skipped[] = ['item_id' => (int)$item['id'], 'employee_id' => (int)$item['employee_id'], 'error' => $this->payslipError($period)];
                    continue;
                }
                if ($item['status'] !== 'OPEN') {
                    $skipped[] = ['item_id' => (int)$item['id'], 'error' => 'Entry is already locked.'];
                    continue;
                }
                if ($item['amount'] === null || $item['entity_id'] === null) {
                    $skipped[] = ['item_id' => (int)$item['id'], 'error' => $item['amount'] === null ? 'Amount is required.' : 'Employee entity is required.'];
                    continue;
                }
                try {
                    $amount = self::amount($item['amount']);
                    $pf = $this->calculate($amount, $setting, 'pf');
                    $esi = $this->calculate($amount, $setting, 'esi');
                } catch (InvalidArgumentException $e) {
                    $skipped[] = ['item_id' => (int)$item['id'], 'error' => $e->getMessage()];
                    continue;
                }
                if ($month['frozen_setting_id'] === null) {
                    $this->conn->runQuery('UPDATE hr_variable_component_month SET frozen_setting_id = ?, first_locked_by = ?, first_locked_at = UTC_TIMESTAMP() WHERE id = ?', [$setting['id'], $userId, $month['id']]);
                    $month['frozen_setting_id'] = $setting['id'];
                }
                $this->conn->runQuery(
                    "UPDATE hr_variable_component_item SET status = 'LOCKED', entity_id_snapshot = ?, setting_id_snapshot = ?, component_name_snapshot = ?, kind_snapshot = ?, pf_amount = ?, esi_amount = ?, locked_by = ?, locked_at = UTC_TIMESTAMP(), updated_by = ?, version = version + 1 WHERE id = ?",
                    [$item['entity_id'], $setting['id'], $component['name'], $component['kind'], $pf, $esi, $userId, $userId, $item['id']]
                );
                $after = $this->conn->runSingle('SELECT * FROM hr_variable_component_item WHERE id = ?', [$item['id']]);
                $this->audit($componentId, $month['id'], $item['id'], $setting['id'], null, $operationId, 'LOCK', $item, $after, null, $userId);
                $exceeds = $this->conn->runSingle('SELECT CAST(? AS DECIMAL(12,2)) + CAST(? AS DECIMAL(12,2)) > CAST(? AS DECIMAL(12,2)) AS exceeds_amount', [$pf, $esi, $amount]);
                if ((int)$exceeds['exceeds_amount'] === 1) {
                    $warnings[] = ['item_id' => (int)$item['id'], 'warning' => 'PF and ESI deductions exceed the entry amount.'];
                }
                $locked[] = $after;
            }
            $totals = ['amount' => '0.00', 'pf' => '0.00', 'esi' => '0.00'];
            if ($locked) {
                $lockedIds = array_column($locked, 'id');
                $totals = $this->conn->runSingle('SELECT SUM(amount) AS amount, SUM(pf_amount) AS pf, SUM(esi_amount) AS esi FROM hr_variable_component_item WHERE id IN (' . implode(',', array_fill(0, count($lockedIds), '?')) . ')', $lockedIds);
            }
            return ['operation_id' => $operationId, 'locked_count' => count($locked), 'locked' => $locked, 'skipped_count' => count($skipped), 'skipped' => $skipped, 'warnings' => $warnings, 'totals' => $totals];
        });
    }

    public function unlockEntries($componentId, $period, array $ids, $reason, $userId)
    {
        $componentId = self::id($componentId, 'component_id');
        $period = self::period($period);
        $reason = $this->text($reason, 'reason', 1000);
        if (!$ids || count($ids) > 5000) {
            throw new InvalidArgumentException('Provide between 1 and 5000 item_ids.');
        }
        $ids = array_values(array_unique(array_map(function ($id) { return self::id($id, 'item_id'); }, $ids)));
        return $this->withPayrollTransaction($this->candidateEmployeeIds($componentId, $period, $ids), function ($guarded) use ($componentId, $period, $ids, $reason, $userId) {
            $this->component($componentId, true);
            $month = $this->month($componentId, $period, false);
            $items = $this->conn->runQuery('SELECT * FROM hr_variable_component_item WHERE component_month_id = ? AND removed_at IS NULL AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY id FOR UPDATE', array_merge([$month['id']], $ids));
            if (count($items) !== count($ids)) {
                throw new VariableComponentConflictException('Some selected entries no longer exist in this component and month.');
            }
            $unlocked = [];
            $skipped = [];
            $operationId = $this->uuid();
            foreach ($items as $item) {
                if (!isset($guarded[(int)$item['employee_id']])) {
                    $skipped[] = ['item_id' => (int)$item['id'], 'employee_id' => (int)$item['employee_id'], 'error' => 'The component roster changed; refresh and retry.'];
                    continue;
                }
                if (PayrollInputGuard::isMonthLocked($this->conn, (int)$item['employee_id'], $period)) {
                    $skipped[] = ['item_id' => (int)$item['id'], 'employee_id' => (int)$item['employee_id'], 'error' => $this->payslipError($period)];
                    continue;
                }
                if ($item['status'] !== 'LOCKED') {
                    $skipped[] = ['item_id' => (int)$item['id'], 'error' => 'Entry is not locked.'];
                    continue;
                }
                $this->conn->runQuery("UPDATE hr_variable_component_item SET status = 'OPEN', entity_id_snapshot = NULL, setting_id_snapshot = NULL, component_name_snapshot = NULL, kind_snapshot = NULL, pf_amount = NULL, esi_amount = NULL, locked_by = NULL, locked_at = NULL, updated_by = ?, version = version + 1 WHERE id = ?", [$userId, $item['id']]);
                $after = $this->conn->runSingle('SELECT * FROM hr_variable_component_item WHERE id = ?', [$item['id']]);
                $this->audit($componentId, $month['id'], $item['id'], $item['setting_id_snapshot'], null, $operationId, 'UNLOCK', $item, $after, $reason, $userId);
                $unlocked[] = $after;
            }
            return ['operation_id' => $operationId, 'unlocked_count' => count($unlocked), 'unlocked' => $unlocked, 'skipped_count' => count($skipped), 'skipped' => $skipped];
        });
    }

    private function uuid()
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    public function createTemplate($componentId, $period, $userId)
    {
        $componentId = self::id($componentId, 'component_id');
        $period = self::period($period);
        return $this->transaction(function () use ($componentId, $period, $userId) {
            $this->component($componentId, true);
            $month = $this->month($componentId, $period, false);
            $rows = $this->listEntries(['component_id' => $componentId, 'payroll_period' => $period, 'status' => 'OPEN'], false)['data'];
            if (!$rows) {
                throw new VariableComponentConflictException('There are no open entries for this template.');
            }
            if (count($rows) > 5000) {
                throw new VariableComponentConflictException('The template cannot contain more than 5000 entries.');
            }
            $token = $this->uuid();
            $this->conn->runQuery('INSERT INTO hr_variable_component_template (template_token, template_version, component_month_id, created_by, expires_at) VALUES (?, 1, ?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 7 DAY))', [$token, $month['id'], $userId]);
            $templateId = $this->insertId();
            foreach ($rows as $row) {
                $this->conn->runQuery('INSERT INTO hr_variable_component_template_item (template_id, item_id, item_version, employee_code, source_period) VALUES (?, ?, ?, ?, ?)', [$templateId, $row['id'], $row['version'], $row['emp_code'], $row['source_period']]);
            }
            return ['token' => $token, 'payroll_period' => $period, 'component_id' => $componentId, 'rows' => $rows];
        });
    }

    public function templateManifest($token, $componentId, $period)
    {
        if (!is_string($token) || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $token)) {
            throw new InvalidArgumentException('Invalid template ID.');
        }
        $componentId = self::id($componentId, 'component_id');
        $period = self::period($period);
        $template = $this->conn->runSingle(
            'SELECT t.*, m.component_id, m.payroll_period, vc.code AS component_code
             FROM hr_variable_component_template t JOIN hr_variable_component_month m ON m.id = t.component_month_id
             JOIN hr_variable_component vc ON vc.id = m.component_id
             WHERE t.template_token = ? AND m.component_id = ? AND m.payroll_period = ? AND t.expires_at > UTC_TIMESTAMP()',
            [$token, $componentId, $period]
        );
        if (!$template || (int)$template['template_version'] !== 1) {
            throw new VariableComponentConflictException('Template is invalid, expired, or belongs to another component or month.');
        }
        $template['items'] = $this->conn->runQuery('SELECT * FROM hr_variable_component_template_item WHERE template_id = ? ORDER BY item_id', [$template['id']]);
        return $template;
    }

    public function recordRejectedImport($componentId, $period, $templateId, $filename, array $errors, $userId)
    {
        $month = $this->conn->runSingle('SELECT id FROM hr_variable_component_month WHERE component_id = ? AND payroll_period = ?', [self::id($componentId, 'component_id'), self::period($period)]);
        if (!$month) {
            throw new VariableComponentNotFoundException('Component month not found.');
        }
        $this->conn->runQuery(
            "INSERT INTO hr_variable_component_import_batch (component_month_id, template_id, uploaded_filename, status, error_count, row_results, created_by) VALUES (?, ?, ?, 'REJECTED', ?, ?, ?)",
            [$month['id'], $templateId, mb_substr(basename($filename), 0, 255), count($errors), json_encode($errors, JSON_THROW_ON_ERROR), $userId]
        );
    }

    public function importAmounts($token, $componentId, $period, array $amounts, $filename, $userId)
    {
        $componentId = self::id($componentId, 'component_id');
        $period = self::period($period);
        return $this->withPayrollTransaction($this->candidateEmployeeIds($componentId, $period), function ($guarded) use ($token, $componentId, $period, $amounts, $filename, $userId) {
            $this->component($componentId, true);
            $month = $this->month($componentId, $period, false);
            $template = $this->templateManifest($token, $componentId, $period);
            $current = $this->conn->runQuery(
                "SELECT i.*, e.emp_code FROM hr_variable_component_item i JOIN tbl_employee e ON e.id = i.employee_id
                 WHERE i.component_month_id = ? AND i.status = 'OPEN' AND i.removed_at IS NULL ORDER BY i.id FOR UPDATE",
                [$month['id']]
            );
            if (count($current) !== count($template['items']) || count($amounts) !== count($current)) {
                throw new VariableComponentConflictException('The open roster has changed; download a new template.');
            }
            foreach ($current as $index => $item) {
                $expected = $template['items'][$index];
                if ((int)$item['id'] !== (int)$expected['item_id'] || (int)$item['version'] !== (int)$expected['item_version']
                    || $item['emp_code'] !== $expected['employee_code'] || $item['source_period'] !== $expected['source_period']
                    || !array_key_exists($item['id'], $amounts)) {
                    throw new VariableComponentConflictException('The template is stale; download a new template.');
                }
                self::amount($amounts[$item['id']]);
            }
            $eligible = [];
            $skipped = [];
            foreach ($current as $item) {
                if (!isset($guarded[(int)$item['employee_id']])) {
                    throw new VariableComponentConflictException('The open roster has changed; download a new template.');
                }
                if (PayrollInputGuard::isMonthLocked($this->conn, (int)$item['employee_id'], $period)) {
                    $skipped[] = ['item_id' => (int)$item['id'], 'employee_id' => (int)$item['employee_id'], 'error' => $this->payslipError($period)];
                } else {
                    $eligible[] = $item;
                }
            }
            $this->conn->runQuery(
                "INSERT INTO hr_variable_component_import_batch (component_month_id, template_id, uploaded_filename, status, row_count, imported_count, created_by) VALUES (?, ?, ?, 'IMPORTED', ?, ?, ?)",
                [$month['id'], $template['id'], mb_substr(basename($filename), 0, 255), count($current), count($eligible), $userId]
            );
            $batchId = $this->insertId();
            foreach ($eligible as $item) {
                $this->conn->runQuery("UPDATE hr_variable_component_item SET amount = ?, source = 'EXCEL_IMPORT', version = version + 1, updated_by = ? WHERE id = ?", [self::amount($amounts[$item['id']]), $userId, $item['id']]);
                $after = $this->conn->runSingle('SELECT * FROM hr_variable_component_item WHERE id = ?', [$item['id']]);
                $this->audit($componentId, $month['id'], $item['id'], null, $batchId, null, 'IMPORT', $item, $after, null, $userId);
            }
            return ['batch_id' => $batchId, 'row_count' => count($current), 'imported_count' => count($eligible), 'skipped_count' => count($skipped), 'skipped' => $skipped];
        });
    }
}
