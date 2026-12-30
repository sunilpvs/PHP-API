<?php

require_once __DIR__ . '/VariableComponent.php';
require_once __DIR__ . '/../../vendor/autoload.php';

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class VariableComponentImportException extends InvalidArgumentException
{
    public $errors;

    public function __construct(array $errors)
    {
        $this->errors = $errors;
        parent::__construct('The workbook is invalid; no amounts were imported.');
    }
}

class VariableComponentExcel
{
    private const HEADERS = ['Entry ID', 'Employee Code', 'Employee Name', 'Entity', 'Payroll Period', 'Component Code', 'Source Period', 'Amount'];

    private function put($sheet, $cell, $value)
    {
        $sheet->setCellValueExplicit($cell, (string)($value ?? ''), DataType::TYPE_STRING);
    }

    private function addMoney($left, $right)
    {
        $parts = explode('.', (string)$right, 2);
        $digits = ltrim($parts[0] . substr(str_pad($parts[1] ?? '', 2, '0'), 0, 2), '0');
        $digits = $digits === '' ? '0' : $digits;
        $a = strrev($left);
        $b = strrev($digits);
        $sum = '';
        $carry = 0;
        for ($i = 0, $n = max(strlen($a), strlen($b)); $i < $n || $carry; $i++) {
            $value = ($i < strlen($a) ? (int)$a[$i] : 0) + ($i < strlen($b) ? (int)$b[$i] : 0) + $carry;
            $sum .= (string)($value % 10);
            $carry = intdiv($value, 10);
        }
        return strrev($sum);
    }

    private function formatMoney($minor)
    {
        $minor = str_pad($minor, 3, '0', STR_PAD_LEFT);
        return substr($minor, 0, -2) . '.' . substr($minor, -2);
    }

    public function templateWorkbook(array $template)
    {
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Variable Components');
        $this->put($sheet, 'A1', 'Template ID');
        $this->put($sheet, 'B1', $template['token']);
        $this->put($sheet, 'A2', 'Enter amounts only. Do not edit or remove identity columns.');
        foreach (self::HEADERS as $index => $header) {
            $this->put($sheet, Coordinate::stringFromColumnIndex($index + 1) . '4', $header);
        }
        $sheet->getStyle('A4:H4')->getFont()->setBold(true);
        foreach ($template['rows'] as $index => $row) {
            $values = [$row['id'], $row['emp_code'], $row['employee_name'], $row['entity_name'], $row['payroll_period'], $row['component_code'], $row['source_period'], $row['amount']];
            foreach ($values as $column => $value) {
                $this->put($sheet, Coordinate::stringFromColumnIndex($column + 1) . ($index + 5), $value);
            }
        }
        foreach (range('A', 'H') as $column) {
            $sheet->getColumnDimension($column)->setAutoSize(true);
        }
        return $book;
    }

    public function reportWorkbook(array $rows)
    {
        $headers = ['emp_code', 'employee_name', 'entity_id', 'entity_name', 'component_code', 'component_name', 'kind', 'payroll_period', 'source_period', 'status', 'amount', 'pf_enabled', 'pf_mode', 'pf_value', 'displayed_pf_amount', 'esi_enabled', 'esi_mode', 'esi_value', 'displayed_esi_amount', 'setting_effective_period', 'locked_by', 'locked_at', 'source'];
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Variable Components');
        foreach ($headers as $index => $header) {
            $this->put($sheet, Coordinate::stringFromColumnIndex($index + 1) . '1', $header);
        }
        foreach ($rows as $index => $row) {
            foreach ($headers as $column => $header) {
                $this->put($sheet, Coordinate::stringFromColumnIndex($column + 1) . ($index + 2), $row[$header] ?? null);
            }
        }
        $sheet->getStyle('A1:W1')->getFont()->setBold(true);
        $totals = [];
        foreach ($rows as $row) {
            $key = $row['status'] . ':' . $row['kind'];
            if (!isset($totals[$key])) {
                $totals[$key] = ['status' => $row['status'], 'kind' => $row['kind'], 'count' => 0, 'amount' => '0', 'pf' => '0', 'esi' => '0', 'amount_count' => 0, 'pf_count' => 0, 'esi_count' => 0];
            }
            $totals[$key]['count']++;
            foreach (['amount' => 'amount', 'pf' => 'displayed_pf_amount', 'esi' => 'displayed_esi_amount'] as $total => $field) {
                if ($row[$field] !== null) {
                    $totals[$key][$total] = $this->addMoney($totals[$key][$total], $row[$field]);
                    $totals[$key][$total . '_count']++;
                }
            }
        }
        $summary = $book->createSheet();
        $summary->setTitle('Summary');
        $summaryHeaders = ['status', 'kind', 'entry_count', 'amount_total', 'pf_total', 'esi_total'];
        foreach ($summaryHeaders as $index => $header) {
            $this->put($summary, Coordinate::stringFromColumnIndex($index + 1) . '1', $header);
        }
        $line = 2;
        foreach ($totals as $total) {
            $values = [$total['status'], $total['kind'], $total['count'],
                $total['amount_count'] ? $this->formatMoney($total['amount']) : '',
                $total['pf_count'] ? $this->formatMoney($total['pf']) : '',
                $total['esi_count'] ? $this->formatMoney($total['esi']) : ''];
            foreach ($values as $index => $value) {
                $this->put($summary, Coordinate::stringFromColumnIndex($index + 1) . $line, $value);
            }
            $line++;
        }
        $this->put($summary, 'A' . ($line + 1), 'OPEN totals are previews; missing amounts are excluded.');
        $summary->getStyle('A1:F1')->getFont()->setBold(true);
        return $book;
    }

    public function stream(Spreadsheet $book, $filename)
    {
        if (headers_sent($file, $line)) {
            throw new RuntimeException("Cannot download workbook: output started at $file:$line.");
        }
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Access-Control-Expose-Headers: Content-Disposition');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: private, no-store');
        (new Xlsx($book))->save('php://output');
        $book->disconnectWorksheets();
    }

    public function importWorkbook(array $file, $componentId, $period, $userId, VariableComponent $service)
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || empty($file['tmp_name'])) {
            throw new InvalidArgumentException('A valid Excel workbook upload is required.');
        }
        if (strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION)) !== 'xlsx') {
            throw new InvalidArgumentException('Only .xlsx workbooks are supported.');
        }
        if (!isset($file['size']) || $file['size'] <= 0 || $file['size'] > 10485760) {
            throw new InvalidArgumentException('Workbook size must be between 1 byte and 10 MB.');
        }
        $zip = new ZipArchive();
        if ($zip->open($file['tmp_name']) !== true) {
            throw new InvalidArgumentException('The uploaded file is not a valid .xlsx workbook.');
        }
        $size = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $size += $stat['size'];
        }
        $zip->close();
        if ($size > 52428800) {
            throw new InvalidArgumentException('The uncompressed workbook must not exceed 50 MB.');
        }
        try {
            $reader = IOFactory::createReader('Xlsx');
            $book = $reader->load($file['tmp_name']);
        } catch (\PhpOffice\PhpSpreadsheet\Reader\Exception $e) {
            throw new InvalidArgumentException('The uploaded workbook could not be read.', 0, $e);
        }
        $filename = (string)($file['name'] ?? 'variable-components.xlsx');
        $template = null;
        try {
            $sheet = $book->getSheetByName('Variable Components');
            if (!$sheet) {
                throw new InvalidArgumentException('Workbook must contain the Variable Components worksheet.');
            }
            if ($sheet->getHighestDataRow() > 5004 || Coordinate::columnIndexFromString($sheet->getHighestDataColumn()) > 8) {
                throw new InvalidArgumentException('Workbook contains too many rows or unexpected columns.');
            }
            if ($sheet->getCell('B1')->getDataType() === DataType::TYPE_FORMULA) {
                throw new InvalidArgumentException('Template ID cannot be a formula.');
            }
            $token = (string)$sheet->getCell('B1')->getValue();
            $template = $service->templateManifest($token, $componentId, $period);
            $errors = [];
            foreach (self::HEADERS as $index => $header) {
                $cell = $sheet->getCell(Coordinate::stringFromColumnIndex($index + 1) . '4');
                if ($cell->getDataType() === DataType::TYPE_FORMULA || $cell->getValue() !== $header) {
                    $errors[] = ['row' => 4, 'error' => 'Workbook headers do not match the template.'];
                    break;
                }
            }
            $expected = [];
            foreach ($template['items'] as $item) {
                $expected[(string)$item['item_id']] = $item;
            }
            $seen = [];
            $amounts = [];
            for ($row = 5; $row <= $sheet->getHighestDataRow(); $row++) {
                $values = [];
                $formula = false;
                for ($col = 1; $col <= 8; $col++) {
                    $cell = $sheet->getCell(Coordinate::stringFromColumnIndex($col) . $row);
                    $formula = $formula || $cell->getDataType() === DataType::TYPE_FORMULA;
                    $values[] = $cell->getValue();
                }
                if (count(array_filter($values, function ($value) { return $value !== null && $value !== ''; })) === 0) {
                    continue;
                }
                $id = (string)$values[0];
                if ($formula || !isset($expected[$id]) || isset($seen[$id])) {
                    $errors[] = ['row' => $row, 'error' => 'Formula, unknown entry or duplicate entry.'];
                    continue;
                }
                $seen[$id] = true;
                $item = $expected[$id];
                if ((string)$values[1] !== $item['employee_code'] || (string)$values[4] !== $template['payroll_period']
                    || (string)$values[5] !== $template['component_code'] || (string)$values[6] !== $item['source_period']) {
                    $errors[] = ['row' => $row, 'error' => 'Entry identity or month does not match the template.'];
                    continue;
                }
                try {
                    $amounts[$id] = VariableComponent::amount($values[7]);
                } catch (InvalidArgumentException $e) {
                    $errors[] = ['row' => $row, 'error' => $e->getMessage()];
                }
            }
            foreach ($expected as $id => $item) {
                if (!isset($seen[$id])) {
                    $errors[] = ['item_id' => $id, 'error' => 'Entry is missing from the workbook.'];
                }
            }
            if ($errors) {
                throw new VariableComponentImportException($errors);
            }
            return $service->importAmounts($token, $componentId, $period, $amounts, $filename, $userId);
        } catch (VariableComponentImportException $e) {
            $service->recordRejectedImport($componentId, $period, $template['id'] ?? null, $filename, $e->errors, $userId);
            throw $e;
        } catch (VariableComponentConflictException $e) {
            $service->recordRejectedImport($componentId, $period, $template['id'] ?? null, $filename, [['error' => $e->getMessage()]], $userId);
            throw $e;
        } finally {
            $book->disconnectWorksheets();
        }
    }
}
