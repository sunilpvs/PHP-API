<?php

require_once __DIR__ . '/bootstrap.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    payslipMethodNotAllowed('GET');
    exit;
}

try {
    $filters = $_GET;
    if (isset($filters['employee_id']) && is_numeric($filters['employee_id'])) {
        $rbac = rbacAuthorizeEmployee(
            (int)$filters['employee_id'],
            'payslip.read.all',
            null,
            'payslip.read.self'
        );
        if (!$rbac->can('payslip.read.all')) {
            $filters['employee_search'] = '';
            $filters['entity_id'] = '';
            $filters['location_id'] = '';
        }
    } else {
        rbacAuthorize('payslip.read.all');
    }
    payslipSendJson(200, ['data' => $payslipReport->dashboard($filters)]);
} catch (Throwable $error) {
    payslipHandleError($error);
}
