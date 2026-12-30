<?php

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once __DIR__ . '/../../../classes/hr/Advance.php';
require_once __DIR__ . '/../../../classes/hr/AdvanceImport.php';
require_once __DIR__ . '/../../../classes/authentication/middle.php';
require_once __DIR__ . '/../../../classes/authentication/LoginUser.php';
require_once __DIR__ . '/../../../classes/Logger.php';

authenticateJWT();

$config = parse_ini_file($_SERVER['DOCUMENT_ROOT'] . '/app.ini', true);
$debugMode = isset($config['generic']['DEBUG_MODE']) && in_array(strtolower($config['generic']['DEBUG_MODE']), ['1', 'true'], true);
$advanceLogger = new Logger($debugMode, $_SERVER['DOCUMENT_ROOT'] . '/logs');
$advanceAuth = new UserLogin();
$advanceUserId = $advanceAuth->getUserIdFromJWT();
$advanceUsername = $advanceUserId ? $advanceUserId : 'Guest user';
$advanceModule = 'Human Resource Management';
$advanceOb = new Advance();

if (!$advanceUserId) {
    http_response_code(401);
    echo json_encode(['error' => 'A valid authenticated user is required.']);
    exit();
}

function advanceSendJson($statusCode, array $response)
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($response);
}

function advanceHandleApiError(Throwable $error, $logger, $module, $username)
{
    if ($error instanceof AdvanceImportValidationException) {
        advanceSendJson(400, ['error' => $error->getMessage(), 'row_errors' => $error->errors]);
    } elseif ($error instanceof AdvanceConflictException || $error instanceof PayrollInputLockedException || $error instanceof PayrollInputBusyException) {
        advanceSendJson(409, ['error' => $error->getMessage()]);
    } elseif ($error instanceof AdvanceNotFoundException) {
        advanceSendJson(404, ['error' => $error->getMessage()]);
    } elseif ($error instanceof AdvanceMonthNotLockedException) {
        advanceSendJson(409, ['error' => $error->getMessage()]);
    } elseif ($error instanceof InvalidArgumentException) {
        advanceSendJson(400, ['error' => $error->getMessage()]);
    } else {
        advanceSendJson(500, ['error' => 'The advance request could not be completed.']);
        $logger->log('Advance API error: ' . $error->getMessage(), 'api', $module, $username);
    }
}
