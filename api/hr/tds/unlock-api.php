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
    if (!isset($input['payroll_period'], $input['reason'])) {
        throw new InvalidArgumentException('payroll_period and reason are required.');
    }
    if (!is_string($input['reason']) || trim($input['reason']) === '') {
        throw new InvalidArgumentException('A reason is required to unlock TDS employee records.');
    }
    if (strlen($input['reason']) > 1000) {
        throw new InvalidArgumentException('reason must not exceed 1000 characters.');
    }
    $results = $tdsOb->setAllMonthItemLocks(
        $input['payroll_period'],
        false,
        $input['reason'],
        $tdsUserId
    );
    $unlockedCount = count(array_filter($results, function ($result) {
        return $result['status'] === 'unlocked';
    }));
    tdsSendJson(200, [
        'message' => 'TDS employee records processed for unlocking.',
        'unlocked_count' => $unlockedCount,
        'skipped_count' => count($results) - $unlockedCount,
        'results' => $results,
        'data' => $tdsOb->getMonth($input['payroll_period']),
    ]);
} catch (Throwable $e) {
    tdsHandleApiError($e, $tdsLogger, $tdsModule, $tdsUsername);
}
