<?php

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/../../classes/hr/VariableComponent.php';
require_once __DIR__ . '/../../classes/hr/VariableComponentExcel.php';
require_once __DIR__ . '/../../classes/authentication/middle.php';
require_once __DIR__ . '/../../classes/authentication/LoginUser.php';
require_once __DIR__ . '/../../classes/Logger.php';

authenticateJWT();
$vcAuth = new UserLogin();
$vcUserId = $vcAuth->getUserIdFromJWT();
if (!$vcUserId) {
    http_response_code(401);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'A valid authenticated user is required.']);
    exit;
}
$vcConfig = parse_ini_file(__DIR__ . '/../../app.ini', true);
$vcDebug = isset($vcConfig['generic']['DEBUG_MODE']) && in_array(strtolower($vcConfig['generic']['DEBUG_MODE']), ['1', 'true'], true);
$vcLogger = new Logger($vcDebug, __DIR__ . '/../../logs');
$vcService = new VariableComponent();
$vcExcel = new VariableComponentExcel();

function vcJson($status, array $response)
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($response);
}

function vcInput()
{
    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        throw new InvalidArgumentException('A valid JSON object is required.');
    }
    return $input;
}

function vcError(Throwable $error)
{
    global $vcLogger, $vcUserId;
    if ($error instanceof VariableComponentImportException) {
        vcJson(400, ['error' => $error->getMessage(), 'row_errors' => $error->errors]);
    } elseif ($error instanceof VariableComponentConflictException || $error instanceof PayrollInputLockedException || $error instanceof PayrollInputBusyException) {
        vcJson(409, ['error' => $error->getMessage()]);
    } elseif ($error instanceof VariableComponentNotFoundException) {
        vcJson(404, ['error' => $error->getMessage()]);
    } elseif ($error instanceof InvalidArgumentException) {
        vcJson(400, ['error' => $error->getMessage()]);
    } elseif ($error instanceof PDOException && in_array((int)($error->errorInfo[1] ?? 0), [1062, 1205, 1213], true)) {
        vcJson(409, ['error' => 'The record already exists or was changed concurrently. Refresh and retry.']);
    } else {
        $vcLogger->log('Variable components API error: ' . $error->getMessage(), 'api', 'Human Resource Management', $vcUserId);
        vcJson(500, ['error' => 'The variable components request could not be completed.']);
    }
}

function vcMethodNotAllowed($allow)
{
    header('Allow: ' . $allow . ', OPTIONS');
    vcJson(405, ['error' => 'Method not allowed.']);
}
