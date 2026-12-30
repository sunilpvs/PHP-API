<?php

require_once __DIR__ . '/bootstrap.php';

try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        http_response_code(405);
        header('Allow: GET, OPTIONS');
        tdsSendJson(405, ['error' => 'Method not allowed.']);
        exit();
    }
    if (!isset($_GET['employee_id'], $_GET['fy_start_year'])) {
        throw new InvalidArgumentException('employee_id and fy_start_year are required.');
    }
    $rbac = rbacAuthorizeEmployee(
        (int)$_GET['employee_id'],
        'tds.read.all',
        null,
        'tds.read.self'
    );
    $summary = $tdsOb->getEmployeeSummary($_GET['employee_id'], $_GET['fy_start_year']);
    if (!$rbac->can('tds.read.all')) {
        $summary['months'] = array_values(array_filter(
            $summary['months'] ?? [],
            static fn(array $month): bool =>
                strtoupper((string)($month['item_lock_status'] ?? '')) === 'LOCKED'
        ));
        $summary['reconciliation_requests'] = array_values(array_filter(
            $summary['reconciliation_requests'] ?? [],
            static fn(array $request): bool =>
                strtoupper((string)($request['status_code'] ?? '')) === 'A'
        ));
    }
    tdsSendJson(200, ['data' => $summary]);
} catch (Throwable $e) {
    tdsHandleApiError($e, $tdsLogger, $tdsModule, $tdsUsername);
}
