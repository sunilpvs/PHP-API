<?php

require_once __DIR__ . '/bootstrap.php';
rbacAuthorize('tds.manage');

$input = tdsReadJsonInput();

try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        header('Allow: POST, OPTIONS');
        tdsSendJson(405, ['error' => 'Method not allowed.']);
        exit();
    }

    $action = strtolower(trim((string)($input['action'] ?? '')));
    $isLock = in_array($action, ['lock', 'lock_selected'], true);
    $isUnlock = in_array($action, ['unlock', 'unlock_selected'], true);
    if (!$isLock && !$isUnlock) {
        throw new InvalidArgumentException('action must be lock, lock_selected, unlock, or unlock_selected.');
    }
    if (!isset($input['payroll_period'])) {
        throw new InvalidArgumentException('payroll_period is required.');
    }
    if ($isUnlock && (!isset($input['reason']) || !is_string($input['reason']) || trim($input['reason']) === '')) {
        throw new InvalidArgumentException('A reason is required to unlock TDS employee records.');
    }
    if (isset($input['reason']) && !is_string($input['reason'])) {
        throw new InvalidArgumentException('reason must be a string.');
    }
    if (isset($input['reason']) && strlen($input['reason']) > 1000) {
        throw new InvalidArgumentException('reason must not exceed 1000 characters.');
    }

    if (in_array($action, ['lock', 'unlock'], true)) {
        if (!isset($input['employee_id'])) {
            throw new InvalidArgumentException('employee_id is required.');
        }
        $employeeIds = [$input['employee_id']];
    } else {
        if (!isset($input['employee_ids']) || !is_array($input['employee_ids']) || array_values($input['employee_ids']) !== $input['employee_ids']) {
            throw new InvalidArgumentException('employee_ids must be a non-empty array of positive integers.');
        }
        $employeeIds = $input['employee_ids'];
    }

    $results = $tdsOb->setMonthItemLocks(
        $input['payroll_period'],
        $employeeIds,
        $isLock,
        $input['reason'] ?? '',
        $tdsUserId
    );
    $successStatus = $isLock ? 'locked' : 'unlocked';
    $successCount = count(array_filter($results, function ($result) use ($successStatus) {
        return $result['status'] === $successStatus;
    }));
    $skippedCount = count($results) - $successCount;
    tdsSendJson(200, [
        'message' => $isLock ? 'TDS employee records processed for locking.' : 'TDS employee records processed for unlocking.',
        $isLock ? 'locked_count' : 'unlocked_count' => $successCount,
        'skipped_count' => $skippedCount,
        'results' => $results,
    ]);
} catch (Throwable $e) {
    tdsHandleApiError($e, $tdsLogger, $tdsModule, $tdsUsername);
}
