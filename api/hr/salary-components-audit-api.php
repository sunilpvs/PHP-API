<?php

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/../../classes/hr/SalaryComponents.php';
require_once __DIR__ . '/../../classes/authentication/middle.php';
require_once __DIR__ . '/../../classes/Logger.php';
require_once __DIR__ . '/../../classes/authentication/LoginUser.php';

authenticateJWT();

$config = parse_ini_file($_SERVER['DOCUMENT_ROOT'] . '/app.ini', true);
$debugMode = isset($config['generic']['DEBUG_MODE'])
    && in_array(strtolower($config['generic']['DEBUG_MODE']), ['1', 'true'], true);
$logger = new Logger($debugMode, $_SERVER['DOCUMENT_ROOT'] . '/logs');
$salaryComponents = new SalaryComponents();
$auth = new UserLogin();
$username = $auth->getUserIdFromJWT() ?: 'guest';
$module = 'Human Resource Management';

function salaryComponentAuditRespond($statusCode, array $response, $request, $logger): void
{
    http_response_code($statusCode);
    echo json_encode($response);
    $logger->logRequestAndResponse($request, $response);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET, OPTIONS');
    salaryComponentAuditRespond(405, ['error' => 'Method not allowed. Only GET requests are allowed.'], $_REQUEST, $logger);
    exit;
}

rbacAuthorize('salary_component.read.all');

try {
    $filters = $salaryComponents->normalizeAuditFilters($_GET);
    $page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
    $limit = isset($_GET['limit']) ? max(1, min(100, (int)$_GET['limit'])) : 10;
    $offset = ($page - 1) * $limit;
    $audit = $salaryComponents->getPaginatedSalaryComponentAudit(
        $limit,
        $offset,
        $filters,
        $module,
        $username
    );
    $total = $salaryComponents->getSalaryComponentAuditCount($filters, $module, $username);

    salaryComponentAuditRespond(200, [
        'total' => $total,
        'page' => $page,
        'limit' => $limit,
        'audit' => $audit,
        'applied_filters' => (object)$filters,
    ], $_GET, $logger);
} catch (InvalidArgumentException $exception) {
    salaryComponentAuditRespond(400, ['error' => $exception->getMessage()], $_GET, $logger);
} catch (Throwable $exception) {
    $logger->log('Failed to retrieve salary component audit: ' . $exception->getMessage(), 'api', $module, $username);
    salaryComponentAuditRespond(500, ['error' => 'Unable to retrieve salary component audit.'], $_GET, $logger);
}
