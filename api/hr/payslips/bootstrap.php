<?php

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/../../../classes/hr/payslips/Payslip.php';
require_once __DIR__ . '/../../../classes/hr/payslips/PayslipPdf.php';
require_once __DIR__ . '/../../../classes/hr/payslips/PayslipReport.php';
require_once __DIR__ . '/../../../classes/authentication/middle.php';
require_once __DIR__ . '/../../../classes/authentication/LoginUser.php';
require_once __DIR__ . '/../../../classes/Logger.php';

authenticateJWT();

$payslipAuth = new UserLogin();
$payslipUserId = $payslipAuth->getUserIdFromJWT();
if (!$payslipUserId) {
    http_response_code(401);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'A valid authenticated user is required.']);
    exit;
}

$payslipConfig = parse_ini_file(__DIR__ . '/../../../app.ini', true);
$payslipDebug = isset($payslipConfig['generic']['DEBUG_MODE'])
    && in_array(strtolower($payslipConfig['generic']['DEBUG_MODE']), ['1', 'true'], true);
$payslipLogger = new Logger($payslipDebug, __DIR__ . '/../../../logs');
$payslipService = new Payslip();
$payslipPdf = new PayslipPdf($payslipService);
$payslipReport = new PayslipReport();

function payslipSendJson(int $status, array $response): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($response, JSON_UNESCAPED_UNICODE);
}

function payslipReadJson(): array
{
    try {
        $input = json_decode(file_get_contents('php://input'), true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        throw new InvalidArgumentException('A valid JSON object is required.');
    }
    if (!is_array($input)) {
        throw new InvalidArgumentException('A valid JSON object is required.');
    }

    return $input;
}

function payslipHandleError(Throwable $error): void
{
    global $payslipLogger, $payslipUserId;

    if ($error instanceof PayslipNotFoundException) {
        payslipSendJson(404, ['error' => $error->getMessage()]);
    } elseif ($error instanceof PayslipConflictException || $error instanceof PayrollInputBusyException) {
        payslipSendJson(409, ['error' => $error->getMessage()]);
    } elseif ($error instanceof InvalidArgumentException) {
        payslipSendJson(400, ['error' => $error->getMessage()]);
    } elseif (
        $error instanceof PDOException
        && in_array((int)($error->errorInfo[1] ?? 0), [1062, 1205, 1213], true)
    ) {
        payslipSendJson(409, ['error' => 'The payslip was changed concurrently. Refresh and retry.']);
    } else {
        $payslipLogger->log(
            'Payslip API error for user ' . (int)$payslipUserId . ': ' . $error->getMessage(),
            'ERROR',
            'api'
        );
        payslipSendJson(500, ['error' => 'The payslip request could not be completed.']);
    }
}

function payslipMethodNotAllowed(string $allow): void
{
    header('Allow: ' . $allow . ', OPTIONS');
    payslipSendJson(405, ['error' => 'Method not allowed.']);
}
