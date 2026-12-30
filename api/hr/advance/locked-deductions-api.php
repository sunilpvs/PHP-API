<?php

require_once __DIR__ . '/bootstrap.php';
rbacAuthorizeEmployee(
    (int)($_GET['employee_id'] ?? 0),
    'advance.read.all',
    null,
    'advance.read.self'
);

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    http_response_code(405);
    header('Allow: GET, OPTIONS');
    advanceSendJson(405, ['error' => 'Method not allowed.']);
    exit();
}

try {
    if (!isset($_GET['payroll_period'], $_GET['employee_id'])) {
        throw new InvalidArgumentException('payroll_period and employee_id are required.');
    }
    $result = $advanceOb->getLockedDeductions($_GET['payroll_period'], $_GET['employee_id']);
    advanceSendJson(200, ['data' => $result]);
} catch (Throwable $e) {
    advanceHandleApiError($e, $advanceLogger, $advanceModule, $advanceUsername);
}
