<?php
require_once __DIR__ . '/bootstrap.php';

try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        vcMethodNotAllowed('GET');
    } elseif (($_GET['type'] ?? '') === 'template') {
        rbacAuthorize('variable_component.prepare');
        $template = $vcService->createTemplate($_GET['component_id'] ?? null, $_GET['payroll_period'] ?? null, $vcUserId);
        $vcExcel->stream($vcExcel->templateWorkbook($template), 'variable-components-template.xlsx');
    } elseif (($_GET['type'] ?? '') === 'report') {
        rbacAuthorize('variable_component.read.all');
        $rows = $vcService->listEntries($_GET, false)['data'];
        $vcExcel->stream($vcExcel->reportWorkbook($rows), 'variable-components-report.xlsx');
    } else {
        throw new InvalidArgumentException('type must be template or report.');
    }
} catch (Throwable $e) {
    vcError($e);
}
