<?php

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed. Only GET requests are allowed.']);
    exit;
}

require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/DbController.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/lms/LeaveRequests.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/authentication/middle.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/authentication/LoginUser.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/Logger.php';

authenticateLmsJWT();
rbacAuthorizeAny(['leave.read.all', 'leave.read.assigned', 'leave.self']);
$auth = new UserLogin();
$email = $auth->getEmailFromJWT();
$username = $auth->getUserIdFromJWT() ?: 'Guest';
$module = 'Leave Management System';
$config = parse_ini_file($_SERVER['DOCUMENT_ROOT'] . '/app.ini', true);
$debugMode = isset($config['generic']['DEBUG_MODE']) && in_array(strtolower($config['generic']['DEBUG_MODE']), ['1', 'true'], true);
$logger = new Logger($debugMode, $_SERVER['DOCUMENT_ROOT'] . '/logs');

$requestId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($requestId === false || $requestId === null) {
    http_response_code(400);
    echo json_encode(['error' => 'A valid leave request id is required.']);
    exit;
}

try {
    $leaveRequests = new LeaveRequests();
    $relativePath = $leaveRequests->getLeaveDocumentPath($requestId, $email, $module, $username);
    if (!$relativePath || !preg_match('#^lms/documents/[0-9]+/[a-f0-9]{32}\.(pdf|jpg|png)$#', $relativePath)) {
        http_response_code(404);
        echo json_encode(['error' => 'Document not found or you are not authorized to view it.']);
        exit;
    }

    $storageRoot = realpath(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'lms' . DIRECTORY_SEPARATOR . 'documents');
    $documentPath = realpath(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath));
    if (!$storageRoot || !$documentPath
        || strncasecmp($documentPath, $storageRoot . DIRECTORY_SEPARATOR, strlen($storageRoot . DIRECTORY_SEPARATOR)) !== 0
        || !is_file($documentPath)) {
        http_response_code(404);
        echo json_encode(['error' => 'Document not found.']);
        exit;
    }

    $extension = strtolower(pathinfo($documentPath, PATHINFO_EXTENSION));
    $mimeTypes = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'png' => 'image/png'];
    header('Cache-Control: private, no-store, max-age=0');
    header('Content-Type: ' . $mimeTypes[$extension]);
    header('Content-Length: ' . filesize($documentPath));
    header('Content-Disposition: attachment; filename="leave-document-' . $requestId . '.' . $extension . '"');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    readfile($documentPath);
} catch (Exception $e) {
    $logger->log('Error retrieving leave document: ' . $e->getMessage(), 'error');
    http_response_code(500);
    echo json_encode(['error' => 'Unable to retrieve the leave document.']);
}
