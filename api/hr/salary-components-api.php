<?php

require_once __DIR__ . '/../../classes/hr/SalaryComponents.php';
require_once __DIR__ . '/../../classes/authentication/middle.php';
require_once __DIR__ . '/../../classes/Logger.php';
require_once __DIR__ . '/../../classes/authentication/LoginUser.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    echo json_encode(['error' => 'Method not allowed. Only GET requests are allowed.']);
    exit;
}

authenticateJWT();

$config = parse_ini_file($_SERVER['DOCUMENT_ROOT'] . '/app.ini', true);
$debugMode = isset($config['generic']['DEBUG_MODE'])
    && in_array(strtolower($config['generic']['DEBUG_MODE']), ['1', 'true'], true);
$logger = new Logger($debugMode, $_SERVER['DOCUMENT_ROOT'] . '/logs');

$salaryComponents = new SalaryComponents();
$auth = new UserLogin();
$username = $auth->getUserIdFromJWT() ?: 'guest';
$module = 'Human Resource Management';

function salaryComponentsApiRespond($statusCode, array $response, $request, $logger): void
{
    http_response_code($statusCode);
    echo json_encode($response);
    $logger->logRequestAndResponse($request, $response);
}

try {
    if (isset($_GET['employee_id'])) {
        if (!is_numeric($_GET['employee_id']) || (int) $_GET['employee_id'] <= 0) {
            salaryComponentsApiRespond(
                400,
                ['error' => 'Employee ID must be a valid positive number.'],
                $_GET,
                $logger
            );
            exit;
        }

        $employeeId = (int) $_GET['employee_id'];
        rbacAuthorizeEmployee(
            $employeeId,
            'salary_component.read.all',
            null,
            'salary_component.read.self'
        );
        if (isset($_GET['active']) && strtolower((string) $_GET['active']) === 'true') {
            $components = $salaryComponents->getActiveSalaryComponentsByEmployeeId(
                $employeeId,
                $module,
                $username
            );
            $component = $components[0] ?? null;
            salaryComponentsApiRespond(
                $component ? 200 : 404,
                $component ?: ['error' => 'Active salary components not found.'],
                $_GET,
                $logger
            );
            exit;
        }

        $components = $salaryComponents->getSalaryComponentsByEmployeeId(
            $employeeId,
            $module,
            $username
        );
        salaryComponentsApiRespond(200, ['salary_components' => $components], $_GET, $logger);
        exit;
    }

    rbacAuthorize('salary_component.read.all');
    $page = isset($_GET['page']) ? max(1, (int) $_GET['page']) : 1;
    $limit = isset($_GET['limit']) ? max(1, (int) $_GET['limit']) : 10;
    $offset = ($page - 1) * $limit;
    $components = $salaryComponents->getPaginatedSalaryComponents(
        $limit,
        $offset,
        $module,
        $username
    );
    $total = $salaryComponents->getSalaryComponentsCount($module, $username);

    salaryComponentsApiRespond(200, [
        'total' => $total,
        'page' => $page,
        'limit' => min(100, $limit),
        'salary_components' => $components,
    ], $_GET, $logger);
} catch (Exception $exception) {
    salaryComponentsApiRespond(500, ['error' => $exception->getMessage()], $_GET, $logger);
}
