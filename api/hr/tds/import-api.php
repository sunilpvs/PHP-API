<?php

require_once __DIR__ . '/bootstrap.php';
rbacAuthorize('tds.manage');

try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        header('Allow: POST, OPTIONS');
        tdsSendJson(405, ['error' => 'Method not allowed.']);
        exit();
    }
    if (empty($_POST['payroll_period']) || empty($_FILES['file'])) {
        throw new InvalidArgumentException('payroll_period and an Excel file are required.');
    }
    $result = [];
    $month = $tdsImportOb->importWorkbook(
        $_FILES['file'],
        $_POST['payroll_period'],
        $tdsUserId,
        $tdsOb,
        $result
    );
    tdsSendJson(200, array_merge(['message' => 'TDS Excel import processed.', 'data' => $month], $result));
} catch (Throwable $e) {
    tdsHandleApiError($e, $tdsLogger, $tdsModule, $tdsUsername);
}
