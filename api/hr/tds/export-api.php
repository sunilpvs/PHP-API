<?php

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

require_once __DIR__ . '/bootstrap.php';
rbacAuthorize('tds.manage');

function tdsStreamTemplate(array $month)
{
    $spreadsheet = new Spreadsheet();
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle('TDS');
    $sheet->setCellValue('A1', 'Payroll Period');
    $sheet->setCellValueExplicit('B1', $month['payroll_period'], DataType::TYPE_STRING);
    $sheet->setCellValue('A2', 'Financial Year');
    $sheet->setCellValue('B2', 'FY ' . $month['fy_start_year'] . '-' . ((int)$month['fy_start_year'] + 1));
    $headers = ['Employee Code', 'Employee Name', 'Entity', 'TDS Amount'];
    foreach ($headers as $index => $header) {
        $column = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($index + 1);
        $sheet->setCellValue($column . '4', $header);
        $sheet->getStyle($column . '4')->getFont()->setBold(true);
    }
    $row = 5;
    foreach ($month['items'] as $item) {
        $sheet->setCellValueExplicit('A' . $row, (string)$item['emp_code'], DataType::TYPE_STRING);
        $sheet->setCellValue('B' . $row, $item['employee_name']);
        $sheet->setCellValue('C' . $row, $item['entity_name']);
        $sheet->getStyle('D' . $row)->getNumberFormat()->setFormatCode('0.00');
        $row++;
    }
    foreach (range('A', 'D') as $column) {
        $sheet->getColumnDimension($column)->setAutoSize(true);
    }

    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    if (headers_sent($file, $line)) {
        throw new RuntimeException("Cannot export: output already started at $file:$line");
    }
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Access-Control-Expose-Headers: Content-Disposition');
    header('Content-Disposition: attachment; filename="TDS-' . $month['payroll_period'] . '-template.xlsx"');
    header('Cache-Control: max-age=0');
    (new Xlsx($spreadsheet))->save('php://output');
    $spreadsheet->disconnectWorksheets();
}

try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        http_response_code(405);
        header('Allow: GET, OPTIONS');
        tdsSendJson(405, ['error' => 'Method not allowed.']);
        exit();
    }

    if (isset($_GET['template'])) {
        $period = $_GET['payroll_period'] ?? null;
        if (!$period) {
            throw new InvalidArgumentException('payroll_period is required for a TDS template.');
        }
        $month = $tdsOb->getMonth($period);
        if (!$month) {
            throw new TdsNotFoundException('TDS month not found. Refresh the month before downloading its template.');
        }
        tdsStreamTemplate($month);
        exit();
    }

    $exportType = strtolower(trim((string)($_GET['export'] ?? '')));
    $helper = new ExportExcelHelper('TDS-' . date('Y-m-d'));
    if ($exportType === 'month') {
        $rows = $tdsOb->listMonthlyItems([
            'payroll_period' => $_GET['payroll_period'] ?? null,
            'fy_start_year' => $_GET['fy_start_year'] ?? null,
            'entity_id' => $_GET['entity_id'] ?? null,
            'search' => $_GET['search'] ?? null,
            'status' => $_GET['status'] ?? null,
        ]);
        $headers = [
            'emp_code', 'employee_name', 'entity_name', 'payroll_period', 'fy_start_year',
            'tds_amount', 'item_status', 'item_lock_status', 'effective_lock_status',
            'month_status', 'source', 'item_locked_by', 'item_locked_at', 'locked_by', 'locked_at',
        ];
    } elseif ($exportType === 'fy-summary') {
        if (!isset($_GET['fy_start_year'])) {
            throw new InvalidArgumentException('fy_start_year is required for a FY summary export.');
        }
        $rows = $tdsOb->getFySummaryRows($_GET['fy_start_year'], [
            'entity_id' => $_GET['entity_id'] ?? null,
            'search' => $_GET['search'] ?? null,
        ]);
        $headers = [
            'emp_code', 'employee_name', 'entity_name', 'fy_start_year', 'locked_monthly_total',
            'finance_confirmed_total', 'variance_amount', 'positive_deduction_month_count',
            'zero_deduction_month_count', 'reconciliation_status',
        ];
        $headers = array_merge($headers, array_values(Tds::FY_MONTHLY_EXPORT_COLUMNS));
    } else {
        throw new InvalidArgumentException('export must be month or fy-summary; use template=true for a blank monthly template.');
    }
    $helper->generateExportFromRows($rows, $headers);
} catch (Throwable $e) {
    tdsHandleApiError($e, $tdsLogger, $tdsModule, $tdsUsername);
}
