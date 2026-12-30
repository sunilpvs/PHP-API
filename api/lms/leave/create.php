<?php
// endpoint for creating a new leave request. This will be called when an employee applies for a new leave.
// /api/lms/leave/create.php
// All employee leave submissions use this endpoint, including requests that replace an earlier leave.

// only allow POST requests
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405); // Method Not Allowed
    echo json_encode(['error' => 'Method not allowed. Only POST requests are allowed.']);
    exit;
}

// include necessary files and initialize classes
require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/lms/LeaveRequests.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/utils/GraphHelper.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/authentication/middle.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/authentication/LoginUser.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/Logger.php';

// Validate login and authenticate JWT
authenticateLmsJWT();
rbacAuthorize('leave.self');

// read app.ini configuration file
$config = parse_ini_file($_SERVER['DOCUMENT_ROOT'] . '/app.ini', true);
$debugMode = isset($config['generic']['DEBUG_MODE']) && in_array(strtolower($config['generic']['DEBUG_MODE']), ['1', 'true'], true);
$logDir = $_SERVER['DOCUMENT_ROOT'] . '/logs';
$logger = new Logger($debugMode, $logDir);
$lettersAndDigitsWithSpacesRegExp = '/^[a-zA-Z0-9\s]+$/';


$method = $_SERVER['REQUEST_METHOD'];
$input = !empty($_POST) ? $_POST : json_decode(file_get_contents('php://input'), true);

$leaveReqOb = new LeaveRequests();
$auth = new UserLogin();
$token = $auth->getMicrosoftAccessToken();
$email = $auth->getEmailFromJWT() ? $auth->getEmailFromJWT() : 'Guest';
$username = $auth->getUserIdFromJWT() ? $auth->getUserIdFromJWT() : 'Guest';
$module = 'Leave Management System';

try {
    $logger->log("Received $method request at /api/lms/leave/create.php");

    // validate input
    // public function createNewLeaveRequest($authToken, $leaveTitle, $emailOfEmployee, $startDate, $endDate, $leaveType, $reason, $createdBy, $module, $username)
    if (!is_array($input) || !isset($input['leaveTitle'], $input['startDate'], $input['endDate'], $input['leaveType'], $input['reason'])) {
        http_response_code(400); // Bad Request
        echo json_encode(['error' => 'Missing required fields. Please provide leaveTitle, startDate, endDate, leaveType, and reason.']);
        exit;
    }

    if (!is_string($input['leaveTitle']) || !preg_match($lettersAndDigitsWithSpacesRegExp, $input['leaveTitle'])) {
        http_response_code(400); // Bad Request
        echo json_encode(['error' => 'Invalid leaveTitle. Only letters and spaces are allowed.']);
        exit;
    }

    $leaveTitle = $input['leaveTitle'];

    // validate startDate and endDate

    $parseDate = static function ($value) {
        if (!is_string($value)) {
            return false;
        }
        $date = DateTime::createFromFormat('!Y-m-d', $value);
        $errors = DateTime::getLastErrors();
        if (!$date || ($errors && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) || $date->format('Y-m-d') !== $value) {
            return false;
        }
        return $date;
    };
    $startDate = $parseDate($input['startDate']);
    $endDate = $parseDate($input['endDate']);
    if (!$startDate || !$endDate) {
        http_response_code(400); // Bad Request
        echo json_encode(['error' => 'Invalid date format. startDate and endDate should be in YYYY-MM-DD format.']);
        exit;
    }

    if ($endDate < $startDate) {
        http_response_code(400); // Bad Request
        echo json_encode(['error' => 'Invalid date range. endDate cannot be before startDate.']);
        exit;
    }

    // if ($leaveReqOb->hasDuplicateNewLeaveRequest($email, $startDate, $endDate, $module, $username)) {
    //     http_response_code(409); // Conflict
    //     echo json_encode(['error' => 'The requested dates overlap an existing pending or active leave request.']);
    //     exit;
    // }

    // validate leaveType
    if (!is_numeric($input['leaveType'])) {
        http_response_code(400); // Bad Request
        echo json_encode(['error' => 'Invalid leaveType. leaveType should be a numeric ID corresponding to a valid leave type.']);
        exit;
    }

    // validate reason
    if (!is_string($input['reason']) || !preg_match($lettersAndDigitsWithSpacesRegExp, $input['reason'])) {
        http_response_code(400); // Bad Request
        echo json_encode(['error' => 'Invalid reason. Only letters and spaces are allowed.']);
        exit;
    }

    // Leave-type balances and event-specific policy checks are enforced by LeaveRequests.

    $leaveType = (int)$input['leaveType'];
    $reason = $input['reason'];

    foreach (['eventDate', 'expectedDeliveryDate'] as $dateField) {
        if (isset($input[$dateField]) && $input[$dateField] !== '' && !$parseDate($input[$dateField])) {
            http_response_code(400);
            echo json_encode(['error' => $dateField . ' must use YYYY-MM-DD format.']);
            exit;
        }
    }

    $policyData = [
        'eventType' => $input['eventType'] ?? null,
        'eventDate' => $input['eventDate'] ?? null,
        'expectedDeliveryDate' => $input['expectedDeliveryDate'] ?? null,
        'previousChildren' => $input['previousChildren'] ?? null,
        'relationship' => $input['relationship'] ?? null,
        'supportingDocument' => $_FILES['supportingDocument'] ?? null
    ];

    $result = $leaveReqOb->createNewLeaveRequest(
        $token,
        $leaveTitle,
        $email,
        $startDate,
        $endDate,
        $leaveType,
        $reason,
        $username,
        $module,
        $username,
        $policyData
    );

    if ($result) {
        http_response_code(201); // Created
        echo json_encode([
            'message' => 'Leave request created successfully.',
            'data' => [
                'id' => (int)$result,
                'leave_reference' => sprintf('LR-%08d', (int)$result)
            ]
        ]);
    } else {
        http_response_code(500); // Internal Server Error
        echo json_encode(['error' => 'Failed to create leave request. Please try again later.']);
    }
} catch (InvalidArgumentException $e) {
    $logger->log("Validation error processing request: " . $e->getMessage(), 'warning');
    http_response_code(400); // Bad Request
    echo json_encode(['error' => $e->getMessage()]);
} catch (Exception $e) {
    $logger->log("Error processing request: " . $e->getMessage(), 'error');
    http_response_code(500); // Internal Server Error
    echo json_encode(['error' => 'An unexpected error occurred. Please try again later.']);
}
