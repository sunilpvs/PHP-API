<?php

require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/DbController.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/hr/Advance.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/classes/utils/ExcelHelper.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/vendor/autoload.php';

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;

class AdvanceImport
{
    private $advance;

    public function __construct()
    {
        $this->advance = new Advance();
    }

    public function importAnnual($file, $fyStartYear, $userId, $dryRun = false)
    {
        $fyStartYear = $this->validateFy($fyStartYear);
        $this->validateUpload($file);
        $annualSheet = $this->readSheet($file['tmp_name'], 'Annual Import', 'annual');
        $annualConfig = $this->createHelperConfig($annualSheet['headers'], 'annual');
        $principalRows = [];
        try {
            $principalSheet = $this->readSheet($file['tmp_name'], 'Principal Repayments', 'principal', true);
            if ($principalSheet !== null) {
                $principalRows = $principalSheet['rows'];
            }
            $annualEmployeesByRef = [];
            foreach ($annualSheet['rows'] as $row) {
                $annualEmployeesByRef[strtoupper(trim((string)$row['advance_ref']))] = trim((string)$row['employee_code']);
            }

            return $this->runWithStaging(
                $file,
                $annualSheet,
                $annualConfig,
                'advance_annual',
                function (array $rows) use ($fyStartYear, $principalRows, $annualEmployeesByRef, $userId, $file, $dryRun) {
                    $repaymentsByRef = $this->sumPrincipalRepaymentsByRef(
                        $principalRows,
                        $annualEmployeesByRef,
                        $fyStartYear
                    );
                    return $this->advance->importAnnualRows(
                        $rows,
                        $fyStartYear,
                        $repaymentsByRef,
                        (int)$userId,
                        basename((string)($file['name'] ?? 'annual-import.xlsx')),
                        $dryRun
                    );
                }
            );
        } catch (Exception $e) {
            $this->recordRejectedImport('ANNUAL', $fyStartYear, $file, count($annualSheet['rows']), $userId, $e);
            throw $e;
        } finally {
            $this->removeConfig($annualConfig);
        }
    }

    public function importPrincipalRepayments($file, $fyStartYear, $userId, $dryRun = false)
    {
        $fyStartYear = $this->validateFy($fyStartYear);
        $this->validateUpload($file);
        $sheet = $this->readSheet($file['tmp_name'], 'Principal Repayments', 'principal');
        $helperConfig = $this->createHelperConfig($sheet['headers'], 'principal');
        try {
            return $this->runWithStaging(
                $file,
                $sheet,
                $helperConfig,
                'advance_principal_repayment',
                function (array $rows) use ($fyStartYear, $userId, $file, $dryRun) {
                    return $this->advance->importPrincipalRepaymentRows(
                        $rows,
                        $fyStartYear,
                        (int)$userId,
                        basename((string)($file['name'] ?? 'principal-repayments.xlsx')),
                        $dryRun
                    );
                }
            );
        } catch (Exception $e) {
            $this->recordRejectedImport('PRINCIPAL_REPAYMENT', $fyStartYear, $file, count($sheet['rows']), $userId, $e);
            throw $e;
        } finally {
            $this->removeConfig($helperConfig);
        }
    }

    private function runWithStaging($file, array $sheet, array $config, $module, callable $import)
    {
        $lockConnection = new DBController();
        $lockName = 'advance_import_' . $module;
        $lock = $lockConnection->runSingle('SELECT GET_LOCK(?, 10) AS acquired', [$lockName]);
        if ((int)($lock['acquired'] ?? 0) !== 1) {
            throw new Exception('Another advance import is running; retry the request.');
        }

        $batchId = null;
        try {
            $helper = new ExcelHelper($config['path']);
            $helper->createTemporaryTable();
            $batchId = $helper->importExcelToTemporaryTable($file);
            $rows = $helper->selectTemporaryTableRows($batchId);
            if (count($rows) !== count($sheet['rows'])) {
                throw new InvalidArgumentException('Some populated spreadsheet rows could not be staged. Check for malformed rows or missing cells.');
            }
            foreach ($rows as &$row) {
                $row['_excel_row'] = (int)$row['excel_row'];
                unset($row['excel_row']);
            }
            unset($row);
            $helper->cleanTemporaryTable($batchId);
            $batchId = null;
            return $import($rows);
        } finally {
            try {
                if ($batchId !== null) {
                    $helper->cleanTemporaryTable($batchId);
                }
            } finally {
                $lockConnection->runSingle('SELECT RELEASE_LOCK(?) AS released', [$lockName]);
            }
        }
    }

    private function readSheet($path, $sheetName, $type, $optional = false)
    {
        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($path);
        $sheet = $spreadsheet->getSheetByName($sheetName);
        if (!$sheet) {
            $spreadsheet->disconnectWorksheets();
            if ($optional) {
                return null;
            }
            throw new InvalidArgumentException('Workbook is missing the "' . $sheetName . '" worksheet.');
        }
        $rawRows = $sheet->toArray(null, true, false, false);
        $spreadsheet->disconnectWorksheets();
        if (empty($rawRows)) {
            throw new InvalidArgumentException('The "' . $sheetName . '" worksheet is empty.');
        }

        $headers = array_map(function ($header) {
            return trim((string)$header);
        }, array_shift($rawRows));
        $mapping = $this->mapHeaders($headers, $type);
        $rows = [];
        foreach ($rawRows as $index => $rawRow) {
            $values = array_values($rawRow);
            if (count($values) > count($headers) && count(array_filter(array_slice($values, count($headers)), function ($value) {
                return $value !== null && trim((string)$value) !== '';
            })) > 0) {
                throw new InvalidArgumentException('A populated row contains cells beyond the header columns.');
            }
            $allEmpty = true;
            foreach ($values as $value) {
                if ($value !== null && trim((string)$value) !== '') {
                    $allEmpty = false;
                    break;
                }
            }
            if ($allEmpty) {
                continue;
            }
            if (count($values) !== count($headers)) {
                throw new InvalidArgumentException('Row ' . ($index + 2) . ' has a different number of cells than the header.');
            }
            $row = [];
            foreach ($mapping as $headerIndex => $column) {
                $row[$column] = $values[$headerIndex];
            }
            $row['_excel_row'] = $index + 2;
            $rows[] = $row;
        }
        if (!$rows && $optional) {
            return ['headers' => $headers, 'rows' => [], 'mapping' => $mapping];
        }
        if (!$rows) {
            throw new InvalidArgumentException('The "' . $sheetName . '" worksheet has no populated data rows.');
        }
        return ['headers' => $headers, 'rows' => $rows, 'mapping' => $mapping];
    }

    private function mapHeaders(array $headers, $type)
    {
        $baseFields = $type === 'annual'
            ? [
                'advance_ref' => ['ADVANCE REF', 'ADVANCE REFERENCE', 'LOAN REF', 'LOAN REFERENCE'],
                'employee_code' => ['EMPLOYEE CODE', 'EMP CODE', 'STAFF CODE'],
                'employee_name' => ['EMPLOYEE NAME', 'NAME'],
                'advance_date' => ['ADVANCE DATE', 'DATE OF ADVANCE'],
                'original_principal' => ['ORIGINAL PRINCIPAL', 'PRINCIPAL AMOUNT', 'ADVANCE AMOUNT'],
                'opening_balance' => ['OPENING BALANCE', 'OPENING BALANCE AS OF APRIL'],
                'monthly_emi' => ['MONTHLY EMI', 'EMI', 'MONTHLY INSTALLMENT'],
                'closing_balance' => ['CLOSING BALANCE', 'CLOSING BALANCE AS OF MARCH']
            ]
            : [
                'advance_ref' => ['ADVANCE REF', 'ADVANCE REFERENCE', 'LOAN REF', 'LOAN REFERENCE'],
                'employee_code' => ['EMPLOYEE CODE', 'EMP CODE', 'STAFF CODE'],
                'employee_name' => ['EMPLOYEE NAME', 'NAME'],
                'repayment_date' => ['REPAYMENT DATE', 'PAYMENT DATE', 'DATE'],
                'amount' => ['AMOUNT', 'REPAYMENT AMOUNT', 'PRINCIPAL REPAYMENT'],
                'reason' => ['REASON', 'PURPOSE', 'REMARKS']
            ];
        $normalized = [];
        foreach ($headers as $index => $header) {
            $key = strtoupper(preg_replace('/\s+/', ' ', trim($header)));
            if ($key === '') {
                continue;
            }
            if (isset($normalized[$key])) {
                throw new InvalidArgumentException('Duplicate worksheet header: ' . $header);
            }
            $normalized[$key] = $index;
        }

        $mapping = [];
        foreach ($baseFields as $column => $aliases) {
            $matched = null;
            foreach ($aliases as $alias) {
                if (isset($normalized[$alias])) {
                    $matched = $normalized[$alias];
                    break;
                }
            }
            if ($matched === null) {
                if ($column === 'employee_name') {
                    continue;
                }
                throw new InvalidArgumentException('Required worksheet column is missing: ' . $aliases[0]);
            }
            $mapping[$matched] = $column;
        }

        if ($type === 'annual') {
            $monthAliases = [
                'JAN' => ['JAN', 'JANUARY'],
                'FEB' => ['FEB', 'FEBRUARY'],
                'MAR' => ['MAR', 'MARCH'],
                'APR' => ['APR', 'APRIL'],
                'MAY' => ['MAY'],
                'JUN' => ['JUN', 'JUNE'],
                'JUL' => ['JUL', 'JULY'],
                'AUG' => ['AUG', 'AUGUST'],
                'SEP' => ['SEP', 'SEPT', 'SEPTEMBER'],
                'OCT' => ['OCT', 'OCTOBER'],
                'NOV' => ['NOV', 'NOVEMBER'],
                'DEC' => ['DEC', 'DECEMBER']
            ];
            $monthsFound = [];
            foreach ($normalized as $header => $index) {
                foreach ($monthAliases as $month => $aliases) {
                    foreach ($aliases as $alias) {
                        if (preg_match('/(^|[^A-Z])' . $alias . '([^A-Z]|$)/', $header)) {
                            if (isset($monthsFound[$month])) {
                                throw new InvalidArgumentException('Multiple columns found for ' . $month . ' recovery.');
                            }
                            $monthsFound[$month] = $index;
                            $mapping[$index] = strtolower($month) . '_recovery';
                            break 2;
                        }
                    }
                }
            }
            if (count($monthsFound) !== 12) {
                $missing = array_diff(array_keys($monthAliases), array_keys($monthsFound));
                throw new InvalidArgumentException('Monthly recovery columns are missing: ' . implode(', ', $missing));
            }
        }

        return $mapping;
    }

    private function createHelperConfig(array $headers, $type)
    {
        $mapping = $this->mapHeaders($headers, $type);
        $module = $type === 'annual' ? 'advance_annual' : 'advance_principal_repayment';
        $table = $type === 'annual' ? 'hr_employee_advance' : 'hr_advance_principal_repayment';
        $sheetName = $type === 'annual' ? 'Annual Import' : 'Principal Repayments';
        $lines = [
            '[sheet]',
            'sheet-name = "' . $sheetName . '"',
            '',
            '[database]',
            'table-name = ' . $table,
            '',
            '[module]',
            'name = ' . $module,
            '',
            '[excel-to-database-mapping]'
        ];
        foreach ($mapping as $index => $column) {
            $header = $headers[$index];
            if (!preg_match('/^[A-Za-z0-9 _-]{1,80}$/', $header)) {
                throw new InvalidArgumentException('Unsupported worksheet header format: ' . $header);
            }
            $lines[] = $header . ' = ' . $column;
        }
        $dateHeader = null;
        foreach ($mapping as $index => $column) {
            if ($column === ($type === 'annual' ? 'advance_date' : 'repayment_date')) {
                $dateHeader = $headers[$index];
                break;
            }
        }
        $lines[] = '';
        $lines[] = '[date-columns]';
        $lines[] = $dateHeader . ' = ' . ($type === 'annual' ? 'advance_date' : 'repayment_date');

        $path = tempnam(sys_get_temp_dir(), 'advance-import-');
        if ($path === false || file_put_contents($path, implode(PHP_EOL, $lines)) === false) {
            if ($path !== false && is_file($path)) {
                unlink($path);
            }
            throw new Exception('Unable to prepare the Excel import configuration.');
        }
        return ['path' => $path, 'mapping' => $mapping];
    }

    private function sumPrincipalRepaymentsByRef(array $rows, array $annualEmployeesByRef, $fyStartYear)
    {
        $start = sprintf('%04d-04-01', $fyStartYear);
        $end = sprintf('%04d-03-31', $fyStartYear + 1);
        $totals = [];
        foreach ($rows as $row) {
            $ref = trim((string)($row['advance_ref'] ?? ''));
            $employeeCode = trim((string)($row['employee_code'] ?? ''));
            $date = $this->normalizeDate($row['repayment_date'] ?? null);
            $amount = $this->amountToCents($row['amount'] ?? null);
            if ($ref === '' || $employeeCode === '' || $date === null || $amount === null
                || trim((string)($row['reason'] ?? '')) === '' || $amount <= 0) {
                throw new InvalidArgumentException('Principal Repayments contains a row missing its reference, employee code, date, positive amount, or reason.');
            }
            if ($date < $start || $date > $end) {
                throw new InvalidArgumentException('Every repayment date must fall within the selected financial year.');
            }
            $normalizedRef = strtoupper($ref);
            if (!isset($annualEmployeesByRef[$normalizedRef])
                || strcasecmp($annualEmployeesByRef[$normalizedRef], $employeeCode) !== 0) {
                throw new InvalidArgumentException('Principal Repayments contains a reference or employee code missing from Annual Import.');
            }
            $totals[$normalizedRef] = ($totals[$normalizedRef] ?? 0) + $amount;
        }
        return $totals;
    }

    private function normalizeDate($value)
    {
        if ($value === null || trim((string)$value) === '') {
            return null;
        }
        if (is_numeric($value)) {
            return Date::excelToDateTimeObject((float)$value)->format('Y-m-d');
        }
        $raw = trim((string)$value);
        foreach (['Y-m-d', 'Y/m/d', 'd-m-Y', 'd/m/Y', 'm-d-Y', 'm/d/Y', 'n-j-Y', 'j-n-Y'] as $format) {
            $date = DateTime::createFromFormat('!' . $format, $raw);
            $errors = DateTime::getLastErrors();
            if ($date && (!$errors || (!$errors['warning_count'] && !$errors['error_count']))) {
                return $date->format('Y-m-d');
            }
        }
        return null;
    }

    private function amountToCents($value)
    {
        if ($value === null || trim((string)$value) === '') {
            return null;
        }
        $raw = trim((string)$value);
        if (!preg_match('/^\d+(?:\.\d{1,2})?$/', $raw)) {
            throw new InvalidArgumentException('Principal Repayments contains an invalid amount.');
        }
        $parts = explode('.', $raw, 2);
        return ((int)$parts[0] * 100) + (int)str_pad($parts[1] ?? '0', 2, '0');
    }

    private function validateUpload($file)
    {
        if (!is_array($file) || !isset($file['tmp_name'], $file['name'], $file['error']) || (int)$file['error'] !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException('A valid Excel workbook upload is required.');
        }
        if (!is_file($file['tmp_name']) || strtolower(pathinfo($file['name'], PATHINFO_EXTENSION)) !== 'xlsx') {
            throw new InvalidArgumentException('Upload an .xlsx workbook.');
        }
        if (filesize($file['tmp_name']) > 10 * 1024 * 1024) {
            throw new InvalidArgumentException('The workbook must be 10 MB or smaller.');
        }
    }

    private function validateFy($value)
    {
        if (!is_string($value) && !is_int($value)) {
            throw new InvalidArgumentException('fy_start_year must be between 2000 and 2100.');
        }
        $raw = trim((string)$value);
        if (!preg_match('/^\d{4}$/', $raw) || (int)$raw < 2000 || (int)$raw > 2100) {
            throw new InvalidArgumentException('fy_start_year must be between 2000 and 2100.');
        }
        return (int)$raw;
    }

    private function recordRejectedImport($type, $fyStartYear, $file, $rowCount, $userId, Exception $error)
    {
        $connection = new DBController();
        $filename = basename((string)($file['name'] ?? 'unknown.xlsx'));
        $errors = $error instanceof AdvanceImportValidationException
            ? $error->errors
            : [['error' => $error->getMessage()]];
        $connection->insert(
            'INSERT INTO hr_advance_import_batch
                (import_type, fy_start_year, uploaded_filename, status, row_count, imported_count, error_report, created_by)
             VALUES (?, ?, ?, \'REJECTED\', ?, 0, ?, ?)',
            [
                $type,
                $fyStartYear,
                $filename,
                (int)$rowCount,
                json_encode($errors),
                (int)$userId
            ],
            'Rejected employee advance import'
        );
    }

    private function removeConfig(array $config)
    {
        if (isset($config['path']) && is_file($config['path'])) {
            unlink($config['path']);
        }
    }
}
