<?php

require_once __DIR__ . '/bootstrap.php';

$method = $_SERVER['REQUEST_METHOD'] ?? '';
try {
    if ($method === 'GET') {
        if (!isset($_GET['payroll_period'])) {
            throw new InvalidArgumentException('payroll_period is required.');
        }
        if (isset($_GET['employee_id']) && is_numeric($_GET['employee_id'])) {
            $employeeId = (int)$_GET['employee_id'];
            rbacAuthorizeEmployee(
                $employeeId,
                'payslip.read.all',
                null,
                'payslip.read.self'
            );
            $status = rbacCurrent()->can('payslip.read.all')
                ? ($_GET['status'] ?? null)
                : 'LOCKED';
            $periodResult = $payslipService->listByPeriod($_GET['payroll_period'], $status);
            $rows = array_values(array_filter(
                $periodResult['data'],
                static fn(array $row): bool => (int)$row['employee_id'] === $employeeId
            ));
            $result = ['total' => count($rows), 'data' => $rows];
        } else {
            rbacAuthorize('payslip.read.all');
            $result = $payslipService->listByPeriod(
                $_GET['payroll_period'],
                $_GET['status'] ?? null
            );
        }
        payslipSendJson(200, $result);
    } elseif ($method === 'POST') {
        rbacAuthorize('payslip.prepare');
        $input = payslipReadJson();
        if (($input['action'] ?? '') !== 'refresh') {
            throw new InvalidArgumentException('action must be refresh.');
        }
        $result = $payslipService->refreshPeriod(
            $input['payroll_period'] ?? null,
            $payslipUserId
        );
        payslipSendJson(200, ['message' => 'Payslip roster refreshed.', 'data' => $result]);
    } else {
        payslipMethodNotAllowed('GET, POST');
    }
} catch (Throwable $error) {
    payslipHandleError($error);
}
