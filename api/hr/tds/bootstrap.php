<?php

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once __DIR__ . '/../../../classes/hr/Tds.php';
require_once __DIR__ . '/../../../classes/hr/TdsImport.php';
require_once __DIR__ . '/../../../classes/authentication/middle.php';
require_once __DIR__ . '/../../../classes/authentication/LoginUser.php';
require_once __DIR__ . '/../../../classes/Logger.php';
require_once __DIR__ . '/../../../classes/utils/ExportExcelHelper.php';

authenticateJWT();

$tdsConfig = parse_ini_file($_SERVER['DOCUMENT_ROOT'] . '/app.ini', true);
$tdsDebugMode = isset($tdsConfig['generic']['DEBUG_MODE'])
    && in_array(strtolower($tdsConfig['generic']['DEBUG_MODE']), ['1', 'true'], true);
$tdsLogger = new Logger($tdsDebugMode, $_SERVER['DOCUMENT_ROOT'] . '/logs');
$tdsAuth = new UserLogin();
$tdsUserId = $tdsAuth->getUserIdFromJWT();
$tdsUsername = $tdsUserId ? $tdsUserId : 'Guest user';
$tdsModule = 'Human Resource Management';
$tdsOb = new Tds();
$tdsImportOb = new TdsImport();

if (!$tdsUserId) {
    http_response_code(401);
    echo json_encode(['error' => 'A valid authenticated user is required.']);
    exit();
}

function tdsSendJson($statusCode, array $response)
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($response);
}

function tdsHandleApiError(Throwable $error, $logger, $module, $username)
{
    if ($error instanceof TdsImportValidationException) {
        tdsSendJson(400, ['error' => $error->getMessage(), 'row_errors' => $error->errors]);
    } elseif ($error instanceof PayrollInputLockedException || $error instanceof PayrollInputBusyException || $error instanceof TdsConflictException) {
        tdsSendJson(409, ['error' => $error->getMessage()]);
    } elseif ($error instanceof TdsNotFoundException) {
        tdsSendJson(404, ['error' => $error->getMessage()]);
    } elseif ($error instanceof InvalidArgumentException) {
        tdsSendJson(400, ['error' => $error->getMessage()]);
    } else {
        tdsSendJson(500, ['error' => 'The TDS request could not be completed.']);
        $logger->log('TDS API error: ' . $error->getMessage(), 'api', $module, $username);
    }
}

function tdsReadJsonInput()
{
    $input = json_decode(file_get_contents('php://input'), true);
    return is_array($input) ? $input : [];
}
