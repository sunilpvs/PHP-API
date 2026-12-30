<?php

require_once $_SERVER['DOCUMENT_ROOT'] . '/vendor/autoload.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/hr/Tds.php';

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Cell\DataType;

class TdsImportValidationException extends InvalidArgumentException
{
    public $errors;

    public function __construct(array $errors)
    {
        $this->errors = $errors;
        parent::__construct('The TDS workbook is invalid; no amounts were imported.');
    }
}

class TdsImport
{
    private const SHEET_NAME = 'TDS';
    private const HEADER_ROW = 4;
    private const FIRST_DATA_ROW = 5;

    public function importWorkbook(array $file, $period, $userId, Tds $tds, array &$result = [])
    {
        $period = trim((string)$period);
        $errors = [];
        if (!isset($file['error']) || (int)$file['error'] !== UPLOAD_ERR_OK || empty($file['tmp_name'])) {
            throw new InvalidArgumentException('A valid Excel workbook upload is required.');
        }
        if (strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION)) !== 'xlsx') {
            throw new InvalidArgumentException('Only .xlsx workbooks are supported.');
        }
        if (isset($file['size']) && (int)$file['size'] > 10485760) {
            throw new InvalidArgumentException('The TDS workbook must not exceed 10 MB.');
        }
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])-01$/D', $period)) {
            throw new InvalidArgumentException('payroll_period must be in YYYY-MM-01 format.');
        }

        try {
            $reader = IOFactory::createReader('Xlsx');
            $reader->setReadDataOnly(false);
            $workbook = $reader->load($file['tmp_name']);
            $sheet = $workbook->getSheetByName(self::SHEET_NAME);
            if (!$sheet) {
                throw new InvalidArgumentException('Workbook must contain a TDS worksheet.');
            }
            if ((string)$sheet->getCell('B1')->getValue() !== $period) {
                $errors[] = ['row' => 1, 'error' => 'Workbook payroll period does not match the selected month.'];
            }
            $headers = ['Employee Code', 'Employee Name', 'Entity', 'TDS Amount'];
            foreach ($headers as $index => $expected) {
                $column = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($index + 1);
                if (trim((string)$sheet->getCell($column . self::HEADER_ROW)->getValue()) !== $expected) {
                    $errors[] = ['row' => self::HEADER_ROW, 'error' => 'Workbook headers do not match the TDS template.'];
                    break;
                }
            }

            $month = $tds->getMonth($period);
            if (!$month) {
                throw new TdsNotFoundException('TDS month not found. Create or refresh the month before importing.');
            }
            $expectedByCode = [];
            foreach ($month['items'] as $item) {
                $expectedByCode[(string)$item['emp_code']] = (int)$item['employee_id'];
            }
            $amounts = [];
            $seenCodes = [];
            $highestRow = $sheet->getHighestDataRow();
            for ($row = self::FIRST_DATA_ROW; $row <= $highestRow; $row++) {
                $codeCell = $sheet->getCell('A' . $row);
                $amountCell = $sheet->getCell('D' . $row);
                $code = trim((string)$codeCell->getValue());
                $amountValue = $amountCell->getValue();
                if ($code === '' && ($amountValue === null || trim((string)$amountValue) === '')) {
                    continue;
                }
                if ($code === '') {
                    $errors[] = ['row' => $row, 'error' => 'Employee Code is required.'];
                    continue;
                }
                if (!isset($expectedByCode[$code])) {
                    $errors[] = ['row' => $row, 'employee_code' => $code, 'error' => 'Employee is not in the refreshed TDS month roster.'];
                    continue;
                }
                if (isset($seenCodes[$code])) {
                    $errors[] = ['row' => $row, 'employee_code' => $code, 'error' => 'Employee Code is duplicated in the workbook.'];
                    continue;
                }
                $seenCodes[$code] = true;
                if ($amountCell->getDataType() === DataType::TYPE_FORMULA) {
                    $errors[] = ['row' => $row, 'employee_code' => $code, 'error' => 'Formula values are not accepted for TDS Amount.'];
                    continue;
                }
                $amount = $this->normalizeWorkbookAmount($amountValue);
                if ($amount === null) {
                    $errors[] = ['row' => $row, 'employee_code' => $code, 'error' => 'TDS Amount must be zero or a positive amount with at most two decimal places.'];
                    continue;
                }
                $amounts[$expectedByCode[$code]] = $amount;
            }

            foreach ($expectedByCode as $code => $employeeId) {
                if (!isset($seenCodes[$code])) {
                    $errors[] = ['employee_code' => $code, 'error' => 'Employee is missing from the complete month roster upload.'];
                }
            }
            if ($errors) {
                $tds->recordRejectedImport($period, $file['name'] ?? 'tds-import.xlsx', $errors, $userId);
                throw new TdsImportValidationException($errors);
            }
            try {
                $skipped = [];
                $month = $tds->importMonthAmounts($period, $amounts, $file['name'] ?? 'tds-import.xlsx', $userId, $skipped);
                $result = [
                    'row_count' => count($amounts),
                    'imported_count' => count($amounts) - count($skipped),
                    'skipped_count' => count($skipped),
                    'skipped' => $skipped,
                ];
                return $month;
            } catch (TdsConflictException $e) {
                $tds->recordRejectedImport(
                    $period,
                    $file['name'] ?? 'tds-import.xlsx',
                    [['error' => $e->getMessage()]],
                    $userId
                );
                throw $e;
            }
        } catch (TdsImportValidationException $e) {
            throw $e;
        } catch (TdsConflictException $e) {
            throw $e;
        } catch (PayrollInputBusyException $e) {
            throw $e;
        } catch (Throwable $e) {
            if ($e instanceof InvalidArgumentException) {
                $tds->recordRejectedImport(
                    $period,
                    $file['name'] ?? 'tds-import.xlsx',
                    [['error' => $e->getMessage()]],
                    $userId
                );
                throw $e;
            }
            if (!$e instanceof TdsNotFoundException && !$e instanceof InvalidArgumentException) {
                $tds->recordRejectedImport(
                    $period,
                    $file['name'] ?? 'tds-import.xlsx',
                    [['error' => 'The workbook could not be read.']],
                    $userId
                );
                throw new InvalidArgumentException('The uploaded TDS workbook could not be read.');
            }
            throw $e;
        }
    }

    private function normalizeWorkbookAmount($value)
    {
        if (!is_scalar($value)) {
            return null;
        }
        $amount = trim((string)$value);
        if (!preg_match('/^(?:0|[1-9]\d{0,9})(?:\.\d{1,2})?$/D', $amount)) {
            return null;
        }
        $parts = explode('.', $amount, 2);
        return $parts[0] . '.' . str_pad($parts[1] ?? '', 2, '0');
    }
}
