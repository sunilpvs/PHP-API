<?php

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../../../classes/utils/ExportExcelHelper.php';

$method = $_SERVER['REQUEST_METHOD'] ?? '';
$input = json_decode(file_get_contents('php://input'), true);
$input = is_array($input) ? $input : [];

try {
    if ($method === 'GET') {
        if (isset($_GET['id']) && is_numeric($_GET['id'])) {
            // Details are loaded first only to determine employee ownership; they are not returned on denial.
        } elseif (isset($_GET['employee_id']) && is_numeric($_GET['employee_id'])) {
            rbacAuthorizeEmployee(
                (int)$_GET['employee_id'],
                'advance.read.all',
                null,
                'advance.read.self'
            );
        } else {
            rbacAuthorize('advance.read.all');
        }
        if (isset($_GET['export'])) {
            $exportType = strtolower(trim((string)$_GET['export']));
            $safeText = function ($value) {
                $text = (string)($value ?? '');
                return preg_match('/^[=+\-@\t\r]/', $text) ? "'" . $text : $text;
            };
            $rows = [];

            if ($exportType === 'advances') {
                $records = $advanceOb->getAllEmployeeAdvances($_GET);
                $headers = [
                    'Advance Ref',
                    'Employee ID',
                    'Employee Code',
                    'Old Employee Code',
                    'Employee Name',
                    'Entity ID',
                    'Entity Name',
                    'Advance Date',
                    'Original Principal',
                    'Tracking Start Period',
                    'Tracking Opening Balance',
                    'Current Balance',
                    'Current EMI',
                    'Status',
                    'Notes'
                ];
                foreach ($records as $record) {
                    $rows[] = [
                        'Advance Ref' => $safeText($record['advance_ref'] ?? null),
                        'Employee ID' => $record['employee_id'],
                        'Employee Code' => $safeText($record['emp_code'] ?? null),
                        'Old Employee Code' => $safeText($record['old_emp_code'] ?? null),
                        'Employee Name' => $safeText($record['employee_name'] ?? null),
                        'Entity ID' => $record['entity_id'],
                        'Entity Name' => $safeText($record['entity_name'] ?? null),
                        'Advance Date' => $record['advance_date'],
                        'Original Principal' => $record['original_principal'],
                        'Tracking Start Period' => $record['tracking_start_period'],
                        'Tracking Opening Balance' => $record['tracking_opening_balance'],
                        'Current Balance' => $record['current_balance'],
                        'Current EMI' => $record['current_emi'],
                        'Status' => $record['status'],
                        'Notes' => $safeText($record['notes'] ?? null)
                    ];
                }
                $fileName = 'Employee-Advances-' . date('Y-m-d');
            } elseif ($exportType === 'fy-summary') {
                if (!isset($_GET['fy_start_year'])) {
                    throw new InvalidArgumentException('fy_start_year is required for an FY summary export.');
                }
                $records = $advanceOb->getFySummary($_GET['fy_start_year'], $_GET);
                $fyStartYear = (int)$_GET['fy_start_year'];
                $headers = [
                    'Financial Year',
                    'Advance Ref',
                    'Employee ID',
                    'Employee Code',
                    'Old Employee Code',
                    'Employee Name',
                    'Entity ID',
                    'Entity Name',
                    'Advance Date',
                    'Original Principal',
                    'Opening Balance',
                    'Disbursed',
                    'EMI Recoveries',
                    'Principal Repayments',
                    'Closing Balance',
                    'Status'
                ];
                foreach ($records as $record) {
                    $rows[] = [
                        'Financial Year' => sprintf('FY %d-%02d', $fyStartYear, ($fyStartYear + 1) % 100),
                        'Advance Ref' => $safeText($record['advance_ref'] ?? null),
                        'Employee ID' => $record['employee_id'],
                        'Employee Code' => $safeText($record['emp_code'] ?? null),
                        'Old Employee Code' => $safeText($record['old_emp_code'] ?? null),
                        'Employee Name' => $safeText($record['employee_name'] ?? null),
                        'Entity ID' => $record['entity_id'],
                        'Entity Name' => $safeText($record['entity_name'] ?? null),
                        'Advance Date' => $record['advance_date'],
                        'Original Principal' => $record['original_principal'],
                        'Opening Balance' => $record['opening_balance'],
                        'Disbursed' => $record['disbursed'],
                        'EMI Recoveries' => $record['emi_recoveries'],
                        'Principal Repayments' => $record['principal_repayments'],
                        'Closing Balance' => $record['closing_balance'],
                        'Status' => $record['status']
                    ];
                }
                $fileName = sprintf('Advance-FY-%d-%02d', $fyStartYear, ($fyStartYear + 1) % 100);
            } else {
                throw new InvalidArgumentException('export must be advances or fy-summary.');
            }

            (new ExportExcelHelper($fileName))->generateExportFromRows($rows, $headers);
        } elseif (isset($_GET['id'])) {
            $result = $advanceOb->getAdvanceDetails($_GET['id']);
            rbacAuthorizeEmployee(
                (int)($result['employee_id'] ?? 0),
                'advance.read.all',
                null,
                'advance.read.self'
            );
        } elseif (isset($_GET['fy_start_year'])
            && !isset($_GET['employee_id'], $_GET['employee_name'], $_GET['entity_id'], $_GET['search'])) {
            $result = $advanceOb->getFySummary($_GET['fy_start_year']);
        } else {
            $result = $advanceOb->getAllEmployeeAdvances($_GET);
        }
        advanceSendJson(200, ['data' => $result]);
    } elseif ($method === 'POST') {
        rbacAuthorize('advance.prepare');
        $action = strtolower(trim((string)($_GET['action'] ?? '')));
        if ($action === 'emi-term') {
            if (!isset($_GET['id'])) {
                throw new InvalidArgumentException('id is required for an EMI term.');
            }
            $result = $advanceOb->addEmiTerm($_GET['id'], $input, $advanceUserId);
            advanceSendJson(200, ['message' => 'EMI term saved successfully.', 'data' => $result]);
        } elseif ($action === 'principal-repayment') {
            if (!isset($_GET['id'])) {
                throw new InvalidArgumentException('id is required for a principal repayment.');
            }
            $result = $advanceOb->recordPrincipalRepayment($_GET['id'], $input, $advanceUserId);
            advanceSendJson(200, ['message' => 'Principal repayment saved successfully.', 'data' => $result]);
        } elseif ($action === '') {
            $result = $advanceOb->createAdvance($input, $advanceUserId);
            advanceSendJson(201, ['message' => 'Advance created successfully.', 'data' => $result]);
        } else {
            throw new InvalidArgumentException('Unsupported advance action.');
        }
    } else {
        http_response_code(405);
        header('Allow: GET, POST, OPTIONS');
        advanceSendJson(405, ['error' => 'Method not allowed.']);
    }
} catch (Throwable $e) {
    advanceHandleApiError($e, $advanceLogger, $advanceModule, $advanceUsername);
}
