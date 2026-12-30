<?php

require_once __DIR__ . '/bootstrap.php';

$method = $_SERVER['REQUEST_METHOD'] ?? '';
$input = tdsReadJsonInput();

try {
    if ($method === 'GET') {
        rbacAuthorize('tds.read.all');
        if (!empty($_GET['payroll_period'])) {
            $month = $tdsOb->getMonth($_GET['payroll_period'], [
                'entity_id' => $_GET['entity_id'] ?? null,
                'search' => $_GET['search'] ?? null,
                'status' => $_GET['status'] ?? null,
            ]);
            if ($month === null) {
                tdsSendJson(404, ['error' => 'TDS month not found. Refresh roster may be required.']);
            } else {
                tdsSendJson(200, ['data' => $month]);
            }
        } else {
            $rows = $tdsOb->listMonths([
                'fy_start_year' => $_GET['fy_start_year'] ?? null,
                'payroll_period' => $_GET['period'] ?? null,
                'month_status' => $_GET['month_status'] ?? null,
            ]);
            tdsSendJson(200, ['total' => count($rows), 'data' => $rows]);
        }
    } elseif ($method === 'POST') {
        rbacAuthorize('tds.manage');
        $action = strtolower(trim((string)($input['action'] ?? '')));
        $period = $input['payroll_period'] ?? null;
        if ($action === 'refresh') {
            $skipped = [];
            $month = $tdsOb->createOrRefreshMonth($period, $tdsUserId, $skipped);
            tdsSendJson(200, [
                'message' => 'TDS month roster refreshed.',
                'skipped_count' => count($skipped),
                'skipped' => $skipped,
                'data' => $month,
            ]);
        } elseif ($action === 'lock') {
            $results = $tdsOb->setAllMonthItemLocks($period, true, '', $tdsUserId);
            $lockedCount = count(array_filter($results, function ($result) {
                return $result['status'] === 'locked';
            }));
            tdsSendJson(200, [
                'message' => 'TDS employee records processed for locking.',
                'locked_count' => $lockedCount,
                'skipped_count' => count($results) - $lockedCount,
                'results' => $results,
                'data' => $tdsOb->getMonth($period),
            ]);
        } else {
            throw new InvalidArgumentException('action must be refresh or lock.');
        }
    } elseif ($method === 'PATCH') {
        rbacAuthorize('tds.manage');
        if (!isset($input['payroll_period'], $input['employee_id']) || !array_key_exists('tds_amount', $input)) {
            throw new InvalidArgumentException('payroll_period, employee_id, and tds_amount are required.');
        }
        $month = $tdsOb->updateMonthItem(
            $input['payroll_period'],
            $input['employee_id'],
            $input['tds_amount'],
            $input['reason'] ?? '',
            $tdsUserId
        );
        tdsSendJson(200, ['message' => 'TDS amount saved.', 'data' => $month]);
    } else {
        http_response_code(405);
        header('Allow: GET, POST, PATCH, OPTIONS');
        tdsSendJson(405, ['error' => 'Method not allowed.']);
    }
} catch (Throwable $e) {
    tdsHandleApiError($e, $tdsLogger, $tdsModule, $tdsUsername);
}
