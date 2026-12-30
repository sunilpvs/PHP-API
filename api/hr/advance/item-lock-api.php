<?php

require_once __DIR__ . '/bootstrap.php';
rbacAuthorize('advance.lock');

$input = json_decode(file_get_contents('php://input'), true);
$input = is_array($input) ? $input : [];

try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        header('Allow: POST, OPTIONS');
        advanceSendJson(405, ['error' => 'Method not allowed.']);
        exit();
    }
    $action = strtolower(trim((string)($input['action'] ?? '')));
    if (!in_array($action, ['lock', 'unlock'], true)) {
        throw new InvalidArgumentException('action must be lock or unlock.');
    }
    $period = $input['payroll_period'] ?? null;
    if (!$period || !isset($input['advance_id'])) {
        throw new InvalidArgumentException('payroll_period and advance_id are required.');
    }
    $reason = $input['reason'] ?? '';
    if (!is_string($reason)) {
        throw new InvalidArgumentException('reason must be a string.');
    }
    if (strlen($reason) > 1000) {
        throw new InvalidArgumentException('reason must not exceed 1000 characters.');
    }
    if ($action === 'unlock' && trim($reason) === '') {
        throw new InvalidArgumentException('A reason is required to unlock an advance record.');
    }

    $month = $advanceOb->setMonthItemLock(
        $period,
        $input['advance_id'],
        $action === 'lock',
        $reason,
        $advanceUserId
    );
    advanceSendJson(200, [
        'message' => $action === 'lock' ? 'Advance record locked.' : 'Advance record unlocked.',
        'data' => $month,
    ]);
} catch (Throwable $e) {
    advanceHandleApiError($e, $advanceLogger, $advanceModule, $advanceUsername);
}
