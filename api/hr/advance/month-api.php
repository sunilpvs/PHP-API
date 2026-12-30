<?php

require_once __DIR__ . '/bootstrap.php';

$method = $_SERVER['REQUEST_METHOD'] ?? '';
$input = json_decode(file_get_contents('php://input'), true);
$input = is_array($input) ? $input : [];
$period = $_GET['period'] ?? $input['payroll_period'] ?? null;

try {
    if ($method === 'GET') {
        rbacAuthorize('advance.read.all');
        if (!$period) {
            throw new InvalidArgumentException('payroll_period is required in YYYY-MM-01 format.');
        }
        $month = $advanceOb->getMonth($period);
        if ($month === null) {
            advanceSendJson(404, ['error' => 'Advance month not found.']);
        } else {
            advanceSendJson(200, ['data' => $month]);
        }
    } elseif ($method === 'POST') {
        if (!$period) {
            throw new InvalidArgumentException('payroll_period is required in YYYY-MM-01 format.');
        }
        $action = strtolower(trim((string)($input['action'] ?? $_GET['action'] ?? '')));
        if ($action === 'preview') {
            rbacAuthorize('advance.prepare');
            $skipped = [];
            $result = $advanceOb->previewMonth($period, $advanceUserId, $skipped);
            advanceSendJson(200, ['message' => 'Advance month preview is ready.', 'skipped_count' => count($skipped), 'skipped' => $skipped, 'data' => $result]);
        } elseif ($action === 'lock') {
            rbacAuthorize('advance.lock');
            $results = [];
            $result = $advanceOb->lockMonth($period, $advanceUserId, $results);
            $count = count(array_filter($results, function ($row) { return $row['status'] === 'locked'; }));
            advanceSendJson(200, ['message' => 'Advance month records processed for locking.', 'locked_count' => $count, 'skipped_count' => count($results) - $count, 'results' => $results, 'data' => $result]);
        } elseif ($action === 'unlock') {
            rbacAuthorize('advance.lock');
            $reason = $input['reason'] ?? null;
            $results = [];
            $result = $advanceOb->unlockMonth($period, $reason, $advanceUserId, $results);
            $count = count(array_filter($results, function ($row) { return $row['status'] === 'unlocked'; }));
            advanceSendJson(200, ['message' => 'Advance month records processed for unlocking.', 'unlocked_count' => $count, 'skipped_count' => count($results) - $count, 'results' => $results, 'data' => $result]);
        } else {
            throw new InvalidArgumentException('action must be preview, lock, or unlock.');
        }
    } elseif ($method === 'PATCH') {
        rbacAuthorize('advance.prepare');
        if (!$period || !isset($input['advance_id'])) {
            throw new InvalidArgumentException('payroll_period and advance_id are required.');
        }
        $result = $advanceOb->updateMonthItem($period, $input['advance_id'], $input, $advanceUserId);
        advanceSendJson(200, ['message' => 'Advance month item updated.', 'data' => $result]);
    } else {
        http_response_code(405);
        header('Allow: GET, POST, PATCH, OPTIONS');
        advanceSendJson(405, ['error' => 'Method not allowed.']);
    }
} catch (Throwable $e) {
    advanceHandleApiError($e, $advanceLogger, $advanceModule, $advanceUsername);
}
