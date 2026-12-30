<?php

require_once __DIR__ . '/bootstrap.php';
rbacAuthorize('advance.read.all');

try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        header('Allow: GET, OPTIONS');
        advanceSendJson(405, ['error' => 'Method not allowed.']);
        exit();
    }
    if (!isset($_GET['payroll_period'], $_GET['advance_id'])) {
        throw new InvalidArgumentException('payroll_period and advance_id are required.');
    }
    $history = $advanceOb->getMonthItemLockHistory($_GET['payroll_period'], $_GET['advance_id']);
    advanceSendJson(200, ['data' => $history]);
} catch (Throwable $e) {
    advanceHandleApiError($e, $advanceLogger, $advanceModule, $advanceUsername);
}
