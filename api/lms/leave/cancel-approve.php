<?php
// endpoint for a manager to approve a leave cancellation request.
// /api/lms/leave/cancel-approve.php

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed. Only POST requests are allowed.']);
    exit;
}

require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/lms/LeaveRequests.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/authentication/middle.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/authentication/LoginUser.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/Logger.php';

authenticateLmsJWT();
rbacAuthorize('leave.manage.all');

$config = parse_ini_file($_SERVER['DOCUMENT_ROOT'] . '/app.ini', true);
$debugMode = isset($config['generic']['DEBUG_MODE']) && in_array(strtolower($config['generic']['DEBUG_MODE']), ['1', 'true'], true);
$logger = new Logger($debugMode, $_SERVER['DOCUMENT_ROOT'] . '/logs');
$input = json_decode(file_get_contents('php://input'), true);
$leaveReqOb = new LeaveRequests();
$auth = new UserLogin();
$email = $auth->getEmailFromJWT() ? $auth->getEmailFromJWT() : 'Guest';
$updatedBy = $auth->getUserIdFromJWT() ? $auth->getUserIdFromJWT() : 'Guest';
$module = 'Leave Management System';

try {
    $requestIdValue = $input['cancellation_request_id'] ?? '';
    $requestIdInput = is_scalar($requestIdValue) ? trim((string)$requestIdValue) : '';
    if (preg_match('/^LC-(\d+)$/i', $requestIdInput, $matches)) {
        $cancellationRequestId = (int)$matches[1];
    } elseif (ctype_digit($requestIdInput)) {
        $cancellationRequestId = (int)$requestIdInput;
    } else {
        $cancellationRequestId = 0;
    }
    if ($cancellationRequestId < 1) {
        http_response_code(400);
        echo json_encode(['error' => 'Please provide a valid cancellation_request_id or LC reference.']);
        exit;
    }

    $comments = isset($input['manager_comments']) ? trim((string)$input['manager_comments']) : '';
    $approved = $leaveReqOb->approveCancellationRequest(
        $cancellationRequestId,
        $comments,
        (int)$updatedBy,
        $email,
        $module,
        $updatedBy
    );

    if ($approved) {
        http_response_code(200);
        echo json_encode([
            'message' => 'Leave cancellation approved and leave balance updated successfully.',
            'data' => [
                'cancellation_request_id' => $cancellationRequestId,
                'cancellation_reference' => sprintf('LC-%08d', $cancellationRequestId)
            ]
        ]);
    } else {
        http_response_code(400);
        echo json_encode(['error' => 'Failed to approve cancellation request. It may already be processed or unauthorized.']);
    }
} catch (Exception $e) {
    $logger->log('Error approving cancellation request: ' . $e->getMessage(), 'error');
    http_response_code(500);
    echo json_encode(['error' => 'An unexpected error occurred. Please try again later.']);
}
