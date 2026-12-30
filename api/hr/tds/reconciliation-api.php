<?php

require_once __DIR__ . '/bootstrap.php';

$method = $_SERVER['REQUEST_METHOD'] ?? '';
$input = tdsReadJsonInput();

try {
    if ($method === 'GET') {
        rbacAuthorize('tds.read.all');
        if (isset($_GET['request_id'])) {
            $request = $tdsOb->getReconciliationRequest($_GET['request_id']);
            if (!$request) {
                tdsSendJson(404, ['error' => 'TDS reconciliation request not found.']);
            } else {
                tdsSendJson(200, ['data' => $request]);
            }
        } else {
            $rows = $tdsOb->listReconciliationRequests([
                'employee_id' => $_GET['employee_id'] ?? null,
                'fy_start_year' => $_GET['fy_start_year'] ?? null,
                'status' => $_GET['status'] ?? null,
                'search' => $_GET['search'] ?? null,
            ]);
            tdsSendJson(200, ['total' => count($rows), 'data' => $rows]);
        }
    } elseif ($method === 'POST') {
        rbacAuthorize('tds.manage');
        $action = strtoupper(trim((string)($input['action'] ?? '')));
        if ($action === 'SUBMIT') {
            foreach (['employee_id', 'through_period', 'finance_confirmed_total'] as $required) {
                if (!array_key_exists($required, $input)) {
                    throw new InvalidArgumentException($required . ' is required.');
                }
            }
            $request = $tdsOb->createReconciliationRequest(
                $input['employee_id'],
                $input['through_period'],
                $input['finance_confirmed_total'],
                $input['variance_reason'] ?? '',
                $tdsUserId
            );
            tdsSendJson(201, ['message' => 'TDS reconciliation submitted for approval.', 'data' => $request]);
        } elseif ($action === 'APPROVE' || $action === 'REJECT') {
            rbacAuthorize('tds.approve');
            if (!isset($input['request_id'])) {
                throw new InvalidArgumentException('request_id is required.');
            }
            $request = $tdsOb->decideReconciliation(
                $input['request_id'],
                $action === 'APPROVE' ? 'APPROVED' : 'REJECTED',
                $input['review_note'] ?? '',
                $tdsUserId
            );
            tdsSendJson(200, ['message' => 'TDS reconciliation ' . strtolower($action) . '.', 'data' => $request]);
        } else {
            throw new InvalidArgumentException('action must be submit, approve, or reject.');
        }
    } else {
        http_response_code(405);
        header('Allow: GET, POST, OPTIONS');
        tdsSendJson(405, ['error' => 'Method not allowed.']);
    }
} catch (Throwable $e) {
    tdsHandleApiError($e, $tdsLogger, $tdsModule, $tdsUsername);
}
