<?php

require_once __DIR__ . '/bootstrap.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    payslipMethodNotAllowed('GET');
    exit;
}

try {
    if (!isset($_GET['payslip_id'])) {
        throw new InvalidArgumentException('payslip_id is required.');
    }

    $details = $payslipService->detailsById($_GET['payslip_id']);
    rbacAuthorizeEmployee(
        (int)($details['payslip']['employee_id'] ?? 0),
        'payslip.read.all',
        null,
        'payslip.read.self'
    );
    if (!rbacCurrent()->can('payslip.read.all')
        && strtoupper((string)($details['payslip']['status'] ?? '')) !== 'LOCKED'
    ) {
        payslipSendJson(403, ['error' => 'Only locked payslips are available for self-service.']);
        exit;
    }
    payslipSendJson(200, ['data' => $details]);
} catch (Throwable $error) {
    payslipHandleError($error);
}
