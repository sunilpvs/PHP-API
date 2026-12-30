<?php

require_once __DIR__ . '/bootstrap.php';
rbacAuthorize('advance.import.principal');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST, OPTIONS');
    advanceSendJson(405, ['error' => 'Method not allowed.']);
    exit();
}

try {
    if (!isset($_GET['fy_start_year'], $_FILES['file'])) {
        throw new InvalidArgumentException('fy_start_year and an Excel file upload are required.');
    }
    $mode = strtolower(trim((string)($_GET['mode'] ?? $_POST['mode'] ?? 'commit')));
    if (!in_array($mode, ['preview', 'commit'], true)) {
        throw new InvalidArgumentException('mode must be preview or commit.');
    }
    $result = (new AdvanceImport())->importPrincipalRepayments(
        $_FILES['file'],
        $_GET['fy_start_year'],
        $advanceUserId,
        $mode === 'preview'
    );
    advanceSendJson(200, ['message' => $result['message'], 'data' => $result]);
} catch (Throwable $e) {
    advanceHandleApiError($e, $advanceLogger, $advanceModule, $advanceUsername);
}
