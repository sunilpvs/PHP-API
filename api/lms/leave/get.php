<?php

// This file is for fetching leave requests and different get operations with filters.
// /api/lms/leave/get.php
// for both employees and approvers. Employees can fetch their own leave requests with filters, while approvers can fetch leave requests of their team members with filters.


if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed. Only GET requests are allowed.']);
    exit;
}


require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/lms/LeaveRequests.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/authentication/middle.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/authentication/LoginUser.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/Logger.php';

// Validate login and authenticate JWT
authenticateLmsJWT();

// read app.ini configuration file
$config = parse_ini_file($_SERVER['DOCUMENT_ROOT'] . '/app.ini', true);
$debugMode = isset($config['generic']['DEBUG_MODE']) && in_array(strtolower($config['generic']['DEBUG_MODE']), ['1', 'true'], true);
$logDir = $_SERVER['DOCUMENT_ROOT'] . '/logs';
$logger = new Logger($debugMode, $logDir);

$method = $_SERVER['REQUEST_METHOD'];
$leaveReqOb = new LeaveRequests();
$auth = new UserLogin();
$email = $auth->getEmailFromJWT() ? $auth->getEmailFromJWT() : 'Guest';
$username = $auth->getUserIdFromJWT() ? $auth->getUserIdFromJWT() : 'Guest';
$token = $auth->getMicrosoftAccessToken();
$module = 'Leave Management System';

$leaveType = (string)($_GET['type'] ?? '');
$managerReadTypes = [
    'pending-approvals',
    'approved-leaves',
    'rejected-leaves',
    'cancellation-requests',
    'pending-cancellation-requests',
];
if (in_array($leaveType, $managerReadTypes, true)) {
    rbacAuthorizeAny(['leave.read.assigned', 'leave.read.all']);
} else {
    rbacAuthorizeAny(['leave.self', 'leave.read.all']);
}

try {
    // log the incoming request
    $logger->log("Received $method request at /api/lms/leave/get.php");


    // get all paginated leaves for the logged in user. 
    // This will be used in the employee dashboard to show all leave requests of the employee.
    // if (isset($_GET['type']) && $_GET['type'] === 'all-leave-requests') {
    //     $page = isset($_GET['page']) && is_numeric($_GET['page']) && $_GET['page'] > 0 ? (int)$_GET['page'] : 1;
    //     $limit = isset($_GET['limit']) && is_numeric($_GET['limit']) && $_GET['limit'] > 0 ? (int)$_GET['limit'] : 10;
    //     $offset = ($page - 1) * $limit;

    //     $leaves = $leaveReqOb->getPaginatedLeaveRequests($module, $username, $limit, $offset);
    //     echo json_encode(['data' => $leaves]);
    //     exit;
    // }

    // get all pending leave requests for the approver. 
    // This will be used in the approver dashboard to show all pending leave requests of the team members.
    if (isset($_GET['type']) && $_GET['type'] === 'pending-approvals') {
        $page = isset($_GET['page']) && is_numeric($_GET['page']) && $_GET['page'] > 0 ? (int)$_GET['page'] : 1;
        $limit = isset($_GET['limit']) && is_numeric($_GET['limit']) && $_GET['limit'] > 0 ? (int)$_GET['limit'] : 10;
        $offset = ($page - 1) * $limit;

        $leaves = $leaveReqOb->getPendingLeavesForApproverEmail($email, $module, $username, $limit, $offset);
        echo json_encode(['data' => $leaves]);
        exit;
    }

    // get all approved leave requests for the approver. 
    // This will be used in the approver dashboard to show all approved leave requests of the team members.
    if (isset($_GET['type']) && $_GET['type'] === 'approved-leaves') {
        $page = isset($_GET['page']) && is_numeric($_GET['page']) && $_GET['page'] > 0 ? (int)$_GET['page'] : 1;
        $limit = isset($_GET['limit']) && is_numeric($_GET['limit']) && $_GET['limit'] > 0 ? (int)$_GET['limit'] : 10;
        $offset = ($page - 1) * $limit;

        $leaves = $leaveReqOb->getApprovedLeavesForApproverEmail($email, $module, $username, $limit, $offset);
        echo json_encode(['data' => $leaves]);
        exit;
    }

    // get rejecteed leave requests for the approver.
    // This will be used in the approver dashboard to show all rejected leave requests of the team members.
    if (isset($_GET['type']) && $_GET['type'] === 'rejected-leaves') {
        $page = isset($_GET['page']) && is_numeric($_GET['page']) && $_GET['page'] > 0 ? (int)$_GET['page'] : 1;
        $limit = isset($_GET['limit']) && is_numeric($_GET['limit']) && $_GET['limit'] > 0 ? (int)$_GET['limit'] : 10;
        $offset = ($page - 1) * $limit;

        $leaves = $leaveReqOb->getRejectedLeavesForApproverEmail($email, $module, $username, $limit, $offset);
        echo json_encode(['data' => $leaves]);
        exit;
    }

    // get leaves for the logged in user.
    if (isset($_GET['type']) && $_GET['type'] === 'my-leaves') {
        $page = isset($_GET['page']) && is_numeric($_GET['page']) && $_GET['page'] > 0 ? (int)$_GET['page'] : 1;
        $limit = isset($_GET['limit']) && is_numeric($_GET['limit']) && $_GET['limit'] > 0 ? (int)$_GET['limit'] : 10;
        $offset = ($page - 1) * $limit;

        $leaves = $leaveReqOb->getLeavesByUserId($username, $module, $username, $limit, $offset);
        echo json_encode(['data' => $leaves]);
        exit;
    }

    // get pending leave requests for the logged in user.
    if (isset($_GET['type']) && $_GET['type'] === 'my-pending-leaves') {
        $page = isset($_GET['page']) && is_numeric($_GET['page']) && $_GET['page'] > 0 ? (int)$_GET['page'] : 1;
        $limit = isset($_GET['limit']) && is_numeric($_GET['limit']) && $_GET['limit'] > 0 ? (int)$_GET['limit'] : 10;
        $offset = ($page - 1) * $limit;

        $leaves = $leaveReqOb->getLeavesByStatusAndUserId($username, 16, $module, $username, $limit, $offset);
        echo json_encode(['data' => $leaves]);
        exit;
    }

    // get approved leave requests for the logged in user.
    if (isset($_GET['type']) && $_GET['type'] === 'my-approved-leaves') {
        $page = isset($_GET['page']) && is_numeric($_GET['page']) && $_GET['page'] > 0 ? (int)$_GET['page'] : 1;
        $limit = isset($_GET['limit']) && is_numeric($_GET['limit']) && $_GET['limit'] > 0 ? (int)$_GET['limit'] : 10;
        $offset = ($page - 1) * $limit;

        $leaves = $leaveReqOb->getLeavesByStatusAndUserId($username, 17, $module, $username, $limit, $offset);
        echo json_encode(['data' => $leaves]);
        exit;
    }

    // get rejected leave requests for the logged in user.
    if (isset($_GET['type']) && $_GET['type'] === 'my-rejected-leaves') {
        $page = isset($_GET['page']) && is_numeric($_GET['page']) && $_GET['page'] > 0 ? (int)$_GET['page'] : 1;
        $limit = isset($_GET['limit']) && is_numeric($_GET['limit']) && $_GET['limit'] > 0 ? (int)$_GET['limit'] : 10;
        $offset = ($page - 1) * $limit;

        $leaves = $leaveReqOb->getLeavesByStatusAndUserId($username, 18, $module, $username, $limit, $offset);
        echo json_encode(['data' => $leaves]);
        exit;
    }

    // get active leave requests for the logged in user.
    if (isset($_GET['type']) && $_GET['type'] === 'my-active-leaves') {
        $page = isset($_GET['page']) && is_numeric($_GET['page']) && $_GET['page'] > 0 ? (int)$_GET['page'] : 1;
        $limit = isset($_GET['limit']) && is_numeric($_GET['limit']) && $_GET['limit'] > 0 ? (int)$_GET['limit'] : 10;
        $offset = ($page - 1) * $limit;

        $leaves = $leaveReqOb->getActiveLeavesByUserId($username, $module, $username, $limit, $offset);
        echo json_encode(['data' => $leaves]);
        exit;
    }

    // get cancelled leave requests for the logged in user.
    if (isset($_GET['type']) && $_GET['type'] === 'my-cancelled-leaves') {
        $page = isset($_GET['page']) && is_numeric($_GET['page']) && $_GET['page'] > 0 ? (int)$_GET['page'] : 1;
        $limit = isset($_GET['limit']) && is_numeric($_GET['limit']) && $_GET['limit'] > 0 ? (int)$_GET['limit'] : 10;
        $offset = ($page - 1) * $limit;

        $leaves = $leaveReqOb->getLeavesByStatusAndUserId($username, 19, $module, $username, $limit, $offset);
        echo json_encode(['data' => $leaves]);
        exit;
    }

    if (isset($_GET['type']) && $_GET['type'] === 'my-cancellation-requests') {
        $page = isset($_GET['page']) && is_numeric($_GET['page']) && $_GET['page'] > 0 ? (int)$_GET['page'] : 1;
        $limit = isset($_GET['limit']) && is_numeric($_GET['limit']) && $_GET['limit'] > 0 ? (int)$_GET['limit'] : 10;
        $offset = ($page - 1) * $limit;

        $requests = $leaveReqOb->getCancellationRequestsByUserId($username, $module, $username, $limit, $offset);
        echo json_encode(['data' => $requests]);
        exit;
    }

    if (isset($_GET['type']) && $_GET['type'] === 'cancellation-requests') {
        $page = isset($_GET['page']) && is_numeric($_GET['page']) && $_GET['page'] > 0 ? (int)$_GET['page'] : 1;
        $limit = isset($_GET['limit']) && is_numeric($_GET['limit']) && $_GET['limit'] > 0 ? (int)$_GET['limit'] : 10;
        $offset = ($page - 1) * $limit;

        $requests = $leaveReqOb->getCancellationRequestsForApproverEmail($email, $module, $username, $limit, $offset);
        echo json_encode(['data' => $requests]);
        exit;
    }

    // get leave report for the logged in user. 
    // This will be used in the reports page to show the leave report of the employee.
    if (isset($_GET['type']) && $_GET['type'] === 'leave-report') {
        $leaves = $leaveReqOb->getLeaveReportByUserId($username, $module, $username);
        echo json_encode(['data' => $leaves]);
        exit;
    }

    // get leave balance for the logged in user.
    if (isset($_GET['type']) && $_GET['type'] === 'leave-balance') {
        $leaveBalance = $leaveReqOb->calculateLeaveBalance($email, $module, $username);
        echo json_encode(['data' => $leaveBalance]);
        exit;
    }

    // get manager name and email for the logged in user. This will be used in the leave application form to show the manager name and email.
    if (isset($_GET['type']) && $_GET['type'] === 'manager-info') {
        $managerInfo = $leaveReqOb->getManagerInfoForUser($token, $email, $module, $username);
        echo json_encode(['data' => $managerInfo]);
        exit;
    }

    // -- APPROVER OPERATIONS --


    // get pending leave requests for the approver (logged in user).
    // This will be used in the approver dashboard to show all pending leave requests of the team members.
    if (isset($_GET['type']) && $_GET['type'] === 'pending-approvals') {
        $page = isset($_GET['page']) && is_numeric($_GET['page']) && $_GET['page'] > 0 ? (int)$_GET['page'] : 1;
        $limit = isset($_GET['limit']) && is_numeric($_GET['limit']) && $_GET['limit'] > 0 ? (int)$_GET['limit'] : 10;
        $offset = ($page - 1) * $limit;

        $leaves = $leaveReqOb->getPendingLeavesForApproverEmail($email, $module, $username, $limit, $offset);
        echo json_encode(['data' => $leaves]);
        exit;
    }

    if (isset($_GET['type']) && $_GET['type'] === 'pending-cancellation-requests') {
        $page = isset($_GET['page']) && is_numeric($_GET['page']) && $_GET['page'] > 0 ? (int)$_GET['page'] : 1;
        $limit = isset($_GET['limit']) && is_numeric($_GET['limit']) && $_GET['limit'] > 0 ? (int)$_GET['limit'] : 10;
        $offset = ($page - 1) * $limit;

        $requests = $leaveReqOb->getPendingCancellationRequestsForApproverEmail($email, $module, $username, $limit, $offset);
        echo json_encode(['data' => $requests]);
        exit;
    }

    // get approved leave requests for the approver (logged in user).
    // This will be used in the approver dashboard to show all approved leave requests of the team members.
    if (isset($_GET['type']) && $_GET['type'] === 'approved-leaves') {
        $page = isset($_GET['page']) && is_numeric($_GET['page']) && $_GET['page'] > 0 ? (int)$_GET['page'] : 1;
        $limit = isset($_GET['limit']) && is_numeric($_GET['limit']) && $_GET['limit'] > 0 ? (int)$_GET['limit'] : 10;
        $offset = ($page - 1) * $limit;

        $leaves = $leaveReqOb->getApprovedLeavesForApproverEmail($email, $module, $username, $limit, $offset);
        echo json_encode(['data' => $leaves]);
        exit;
    }

    // get rejected leave requests for the approver (logged in user).
    // This will be used in the approver dashboard to show all rejected leave requests of the team members.
    if (isset($_GET['type']) && $_GET['type'] === 'rejected-leaves') {
        $page = isset($_GET['page']) && is_numeric($_GET['page']) && $_GET['page'] > 0 ? (int)$_GET['page'] : 1;
        $limit = isset($_GET['limit']) && is_numeric($_GET['limit']) && $_GET['limit'] > 0 ? (int)$_GET['limit'] : 10;
        $offset = ($page - 1) * $limit;

        $leaves = $leaveReqOb->getRejectedLeavesForApproverEmail($email, $module, $username, $limit, $offset);
        echo json_encode(['data' => $leaves]);
        exit;
    }

    // get leave request details by leave request ID for the approver (logged in user).
    // This will be used in the approver dashboard to show the details of a leave request
    if (isset($_GET['type']) && $_GET['type'] === 'leave-details' && isset($_GET['id'])) {
        $requestedId = is_scalar($_GET['id']) ? trim((string)$_GET['id']) : '';
        if (preg_match('/^LR-(\d+)$/i', $requestedId, $matches)) {
            $id = (int)$matches[1];
        } elseif (ctype_digit($requestedId)) {
            $id = (int)$requestedId;
        } else {
            $id = 0;
        }
        $leaveDetails = $id > 0
            ? $leaveReqOb->getLeaveRequestByIdForOwnerOrApprover($id, (int)$username, $email, $module, $username)
            : null;
        if ($leaveDetails) {
            echo json_encode(['data' => $leaveDetails]);
        } else {
            http_response_code(404);
            echo json_encode(['error' => 'Leave request not found or you are not authorized to view this leave request.']);
        }
        exit;
    }

    // -- END OF APPROVER OPERATIONS --

    // -- ADMIN OPERATIONS --
    // These operations can be performed by the admin to view leave requests of any employee, but for now we are not implementing any admin specific operations. Admin can use the existing endpoints with appropriate filters to view leave requests of any employee.

    // ADMIN can see all the leave requests in the system with pagination
    // but cannot approve or reject any leave request. 
    // He can see all the leave balances of all employees but cannot modify them.


    // -- END OF ADMIN OPERATIONS --

} catch (Exception $e) {
    $logger->log("Error processing request at /api/lms/leave/get.php: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'An error occurred while processing the request. Please try again later.']);
    exit;
}