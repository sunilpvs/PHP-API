<?php

require_once __DIR__ . '/bootstrap.php';
rbacAuthorize('tds.read.all');

try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        http_response_code(405);
        header('Allow: GET, OPTIONS');
        tdsSendJson(405, ['error' => 'Method not allowed.']);
        exit();
    }
    if (!isset($_GET['payroll_period'], $_GET['employee_id'])) {
        throw new InvalidArgumentException('payroll_period and employee_id are required.');
    }
    $history = $tdsOb->getEmployeeMonthHistory($_GET['payroll_period'], $_GET['employee_id']);
    tdsSendJson(200, ['data' => $history]);
} catch (Throwable $e) {
    tdsHandleApiError($e, $tdsLogger, $tdsModule, $tdsUsername);
}
