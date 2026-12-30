<?php
// endpoint for an employee to request cancellation of an approved leave request.
// /api/lms/leave/cancel-request.php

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
rbacAuthorize('leave.self');

$config = parse_ini_file($_SERVER['DOCUMENT_ROOT'] . '/app.ini', true);
$debugMode = isset($config['generic']['DEBUG_MODE']) && in_array(strtolower($config['generic']['DEBUG_MODE']), ['1', 'true'], true);
$logger = new Logger($debugMode, $_SERVER['DOCUMENT_ROOT'] . '/logs');
$input = json_decode(file_get_contents('php://input'), true);
$leaveReqOb = new LeaveRequests();
$auth = new UserLogin();
$email = $auth->getEmailFromJWT() ? $auth->getEmailFromJWT() : 'Guest';
$username = $auth->getUserIdFromJWT() ? $auth->getUserIdFromJWT() : 'Guest';
$module = 'Leave Management System';

try {
    if (!isset($input['leave_request_id'], $input['reason'])) {
        http_response_code(400);
        echo json_encode(['error' => 'Please provide leave_request_id and reason.']);
        exit;
    }

    $leaveRequestIdInput = is_scalar($input['leave_request_id'])
        ? trim((string)$input['leave_request_id'])
        : '';
    if (preg_match('/^LR-(\d+)$/i', $leaveRequestIdInput, $matches)) {
        $leaveRequestId = (int)$matches[1];
    } elseif (ctype_digit($leaveRequestIdInput)) {
        $leaveRequestId = (int)$leaveRequestIdInput;
    } else {
        $leaveRequestId = 0;
    }
    if ($leaveRequestId < 1) {
        http_response_code(400);
        echo json_encode(['error' => 'leave_request_id must be a valid request ID or LR reference.']);
        exit;
    }

    $reason = trim((string)$input['reason']);
    if ($reason === '') {
        http_response_code(400);
        echo json_encode(['error' => 'Cancellation reason is required.']);
        exit;
    }

    $created = $leaveReqOb->createCancellationRequest(
        $leaveRequestId,
        (int)$username,
        $email,
        $reason,
        (int)$username,
        $module,
        $username
    );

    if ($created) {
        http_response_code(201);
        echo json_encode([
            'message' => 'Leave cancellation request submitted successfully.',
            'data' => [
                'cancellation_request_id' => (int)$created,
                'cancellation_reference' => sprintf('LC-%08d', (int)$created),
                'leave_request_id' => $leaveRequestId,
                'leave_reference' => sprintf('LR-%08d', $leaveRequestId)
            ]
        ]);
    } else {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to submit leave cancellation request.']);
    }
} catch (InvalidArgumentException $e) {
    $logger->log('Validation error processing cancellation request: ' . $e->getMessage(), 'warning');
    http_response_code(400);
    echo json_encode(['error' => $e->getMessage()]);
} catch (Exception $e) {
    $logger->log('Error processing cancellation request: ' . $e->getMessage(), 'error');
    http_response_code(500);
    echo json_encode(['error' => 'An unexpected error occurred. Please try again later.']);
}
