<?php

require_once __DIR__ . '/bootstrap.php';
rbacAuthorize('payslip.lock');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    payslipMethodNotAllowed('POST');
    exit;
}

try {
    $input = payslipReadJson();
    $action = strtolower(trim((string)($input['action'] ?? '')));
    if ($action === 'lock') {
        $period = $input['payroll_period'] ?? null;
        if (array_key_exists('payslip_ids', $input) && $input['payslip_ids'] === null) {
            throw new InvalidArgumentException('payslip_ids must be omitted or a non-empty array.');
        }
        $ids = array_key_exists('payslip_ids', $input) ? $input['payslip_ids'] : null;
        $result = $payslipService->lockRows($period, $ids, $payslipUserId);
        payslipSendJson(200, ['message' => 'Payslip lock processing completed.', 'data' => $result]);
    } elseif ($action === 'unlock') {
        $result = $payslipService->unlockRows(
            $input['payslip_ids'] ?? null,
            $input['reason'] ?? null,
            $payslipUserId
        );
        payslipSendJson(200, ['message' => 'Payslip unlock processing completed.', 'data' => $result]);
    } else {
        throw new InvalidArgumentException('action must be lock or unlock.');
    }
} catch (Throwable $error) {
    payslipHandleError($error);
}
