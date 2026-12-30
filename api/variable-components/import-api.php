<?php
require_once __DIR__ . '/bootstrap.php';

try {
    rbacAuthorize('variable_component.prepare');
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        vcMethodNotAllowed('POST');
    } elseif (!isset($_FILES['file'])) {
        throw new InvalidArgumentException('An Excel workbook is required.');
    } else {
        $result = $vcExcel->importWorkbook($_FILES['file'], $_POST['component_id'] ?? null, $_POST['payroll_period'] ?? null, $vcUserId, $vcService);
        vcJson(200, ['message' => 'Workbook imported.', 'data' => $result]);
    }
} catch (Throwable $e) {
    vcError($e);
}
