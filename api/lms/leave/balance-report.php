<?php

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed. Only GET requests are allowed.']);
    exit;
}

require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/lms/LeaveReports.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/utils/ExportExcelHelper.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/authentication/middle.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/authentication/LoginUser.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/Logger.php';

authenticateLmsJWT();
rbacAuthorize('leave.read.all');

$config = parse_ini_file($_SERVER['DOCUMENT_ROOT'] . '/app.ini', true);
$debugMode = isset($config['generic']['DEBUG_MODE']) && in_array(strtolower($config['generic']['DEBUG_MODE']), ['1', 'true'], true);
$logger = new Logger($debugMode, $_SERVER['DOCUMENT_ROOT'] . '/logs');
$auth = new UserLogin();
$userId = $auth->getUserIdFromJWT() ?: 'Guest';
$module = 'Leave Management System';

try {
    $leaveReports = new LeaveReports();
    $report = $leaveReports->getLeaveBalanceReport(
        $_GET['from_date'] ?? null,
        $_GET['to_date'] ?? null,
        $module,
        $userId
    );
    $export = new ExportExcelHelper('Leave-Balance-Report-' . $_GET['from_date'] . '-to-' . $_GET['to_date']);
    $export->generateExportFromRows($report['rows'], $report['headers']);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['error' => $e->getMessage()]);
} catch (Throwable $e) {
    $logger->log('Error exporting leave balance report: ' . $e->getMessage(), 'ERROR');
    http_response_code(500);
    echo json_encode(['error' => 'Unable to generate leave balance report. Please try again later.']);
}
