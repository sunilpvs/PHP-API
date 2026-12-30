<?php

require_once __DIR__ . '/bootstrap.php';
rbacAuthorizeEmployee(
    (int)($_GET['employee_id'] ?? 0),
    'tds.read.all',
    null,
    'tds.read.self'
);

try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        http_response_code(405);
        header('Allow: GET, OPTIONS');
        tdsSendJson(405, ['error' => 'Method not allowed.']);
        exit();
    }
    if (!isset($_GET['employee_id'], $_GET['payroll_period'])) {
        throw new InvalidArgumentException('employee_id and payroll_period are required.');
    }
    $result = $tdsOb->getLockedDeduction($_GET['employee_id'], $_GET['payroll_period']);
    tdsSendJson(200, ['data' => $result]);
} catch (Throwable $e) {
    tdsHandleApiError($e, $tdsLogger, $tdsModule, $tdsUsername);
}
