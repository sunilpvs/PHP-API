<?php

use Dompdf\Dompdf;
use Dompdf\Options;

require_once __DIR__ . '/../../vendor/autoload.php';

/**
 * Generates payslip PDFs from structured data or an HTML template.
 *
 * The default layout is the four-column payslip format commonly used for
 * Indian salary statements. A custom HTML template can still be supplied.
 */
class PayslipPdfHelper
{
    private const DEFAULT_COLUMNS = [
        ['key' => 'component', 'label' => 'Component', 'align' => 'left'],
        ['key' => 'value', 'label' => 'Amount', 'align' => 'right'],
    ];

    /**
     * Returns the generated PDF as a binary string.
     */
    public function generate(array $config): string
    {
        $config = $this->normalizeConfig($config);
        $dompdf = new Dompdf($this->createOptions());
        $dompdf->loadHtml($this->buildHtml($config), 'UTF-8');
        $dompdf->setPaper($config['paper'], $config['orientation']);
        $dompdf->render();

        return $dompdf->output();
    }

    /**
     * Generates a PDF and saves it to the supplied path.
     */
    public function save(array $config, string $outputPath): string
    {
        if ($outputPath === '') {
            throw new InvalidArgumentException('The PDF output path cannot be empty.');
        }

        $directory = dirname($outputPath);
        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new RuntimeException("Unable to create PDF output directory: {$directory}");
        }

        $bytes = $this->generate($config);
        if (file_put_contents($outputPath, $bytes) === false) {
            throw new RuntimeException("Unable to write PDF file: {$outputPath}");
        }

        return $outputPath;
    }

    /**
     * Sends a generated PDF as an HTTP response.
     *
     * Use "inline" to display it in the browser or "attachment" to download it.
     */
    public function respond(
        array $config,
        string $fileName = 'payslip.pdf',
        string $disposition = 'attachment'
    ): void
    {
        $fileName = $this->normalizeFileName($fileName);
        if (!in_array($disposition, ['inline', 'attachment'], true)) {
            throw new InvalidArgumentException("Disposition must be 'inline' or 'attachment'.");
        }
        if (headers_sent($file, $line)) {
            throw new RuntimeException("Cannot respond with PDF: output already started at {$file}:{$line}");
        }

        $bytes = $this->generate($config);
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        header('Content-Type: application/pdf');
        header('Access-Control-Expose-Headers: Content-Disposition');
        header('Content-Disposition: ' . $disposition . '; filename="' . $fileName . '"');
        header('Content-Length: ' . strlen($bytes));
        header('Cache-Control: private, max-age=0, must-revalidate');
        echo $bytes;
    }

    /**
     * Streams a generated PDF as an HTTP download.
     */
    public function download(array $config, string $fileName = 'payslip.pdf'): void
    {
        $this->respond($config, $fileName, 'attachment');
    }

    private function normalizeConfig(array $config): array
    {
        $config['company_name'] = trim((string) ($config['company_name'] ?? 'Company'));
        $config['month'] = trim((string) ($config['month'] ?? date('F')));
        $config['year'] = (string) ($config['year'] ?? date('Y'));
        $config['paper'] = strtolower((string) ($config['paper'] ?? 'a4'));
        $config['orientation'] = strtolower((string) ($config['orientation'] ?? 'portrait'));
        $config['currency'] = (string) ($config['currency'] ?? '');
        $config['layout'] = strtolower((string) ($config['layout'] ?? 'classic'));
        $config['columns'] = $config['columns'] ?? self::DEFAULT_COLUMNS;
        $config['rows'] = $config['rows'] ?? [];
        $config['employee_details'] = $config['employee_details'] ?? [];
        $config['earnings'] = $config['earnings'] ?? [];
        $config['deductions'] = $config['deductions'] ?? [];
        $config['summary'] = $config['summary'] ?? [];
        $config['font_sizes'] = array_merge([
            'body' => 10,
            'company_name' => 16,
            'title' => 12,
            'table' => 10,
            'footer' => 10,
        ], is_array($config['font_sizes'] ?? null) ? $config['font_sizes'] : []);

        if (!in_array($config['paper'], ['a4', 'letter', 'legal'], true)) {
            throw new InvalidArgumentException('Paper must be a4, letter, or legal.');
        }
        if (!in_array($config['orientation'], ['portrait', 'landscape'], true)) {
            throw new InvalidArgumentException('Orientation must be portrait or landscape.');
        }
        if (!in_array($config['layout'], ['classic', 'table'], true)) {
            throw new InvalidArgumentException('Layout must be classic or table.');
        }
        if (!is_array($config['columns']) || $config['columns'] === []) {
            throw new InvalidArgumentException('At least one PDF column is required.');
        }
        if (!is_array($config['rows'])) {
            throw new InvalidArgumentException('PDF rows must be an array.');
        }
        foreach ($config['font_sizes'] as $name => $size) {
            if (!is_numeric($size) || (float) $size <= 0) {
                throw new InvalidArgumentException("Font size '{$name}' must be a positive number.");
            }
            $config['font_sizes'][$name] = (float) $size;
        }

        return $config;
    }

    private function createOptions(): Options
    {
        $options = new Options();
        $options->set('isHtml5ParserEnabled', true);
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');

        return $options;
    }

    private function buildHtml(array $config): string
    {
        $employee = is_array($config['employee'] ?? null) ? $config['employee'] : [];
        $logo = $this->buildLogo((string) ($config['logo_path'] ?? ''));
        $table = $config['layout'] === 'classic'
            ? $this->buildClassicPayslip($config, $employee, $logo)
            : $this->buildTable($config['columns'], $config['rows'], $config['currency']);
        $placeholders = [
            '{{company_name}}' => $this->escape($config['company_name']),
            '{{month}}' => $this->escape($config['month']),
            '{{year}}' => $this->escape($config['year']),
            '{{period}}' => $this->escape($config['month'] . ' ' . $config['year']),
            '{{employee_name}}' => $this->escape((string) ($employee['name'] ?? '')),
            '{{employee_id}}' => $this->escape((string) ($employee['id'] ?? '')),
            '{{employee_designation}}' => $this->escape((string) ($employee['designation'] ?? '')),
            '{{logo}}' => $logo,
            '{{payslip_table}}' => $table,
            '{{employee_details}}' => $this->buildEmployeeDetails($config['employee_details']),
            '{{earnings_table}}' => $this->buildSideTable($config['earnings'], 'Earnings', $config['currency']),
            '{{deductions_table}}' => $this->buildSideTable($config['deductions'], 'Deductions', $config['currency']),
            '{{summary_table}}' => $this->buildSummary($config['summary'], $config['currency']),
            '{{footer}}' => $this->escape((string) ($config['footer'] ?? $this->defaultFooter())),
        ];

        if (!empty($config['template_path'])) {
            $template = file_get_contents((string) $config['template_path']);
            if ($template === false) {
                throw new RuntimeException("Unable to read payslip template: {$config['template_path']}");
            }
            return strtr($template, $placeholders);
        }

        $title = $this->escape((string) ($config['title'] ?? 'Payslip'));
        $customCss = (string) ($config['css'] ?? '');

        return '<!doctype html><html><head><meta charset="UTF-8"><style>'
            . $this->defaultCss($config['font_sizes']) . $customCss . '</style></head><body>'
            . '<table class="company-header"><tr><td class="company-logo">' . $logo
            . '</td><td class="company-name">' . $this->escape($config['company_name']) . '</td></tr></table>'
            . '<table class="period"><tr><td>' . $title . ' FOR THE MONTH OF '
            . strtoupper($this->escape($config['month'])) . ' ' . $this->escape($config['year'])
            . '</td></tr></table>'
            . ($config['layout'] === 'classic' ? $table : '<section class="employee"><strong>Employee:</strong> '
            . $this->escape((string) ($employee['name'] ?? '')) . '</section>' . $table)
            . '</body></html>';
    }

    private function buildClassicPayslip(array $config, array $employee, string $logo): string
    {
        $details = $this->normalizeEmployeeDetails($config['employee_details'], $employee);

        $html = '<table class="payslip"><tr><td colspan="4" class="details-title"></td></tr>';
        foreach (array_chunk($details, 2) as $detailPair) {
            $left = $detailPair[0];
            $right = $detailPair[1] ?? ['label' => '', 'value' => ''];
            $html .= '<tr><td class="label">' . $this->escape((string) $left['label'])
                . '</td><td>' . $this->escape((string) $left['value'])
                . '</td><td class="label">' . $this->escape((string) $right['label'])
                . '</td><td>' . $this->escape((string) $right['value']) . '</td></tr>';
        }
        $html .= '<tr class="section"><th>Earnings</th><th>Amount</th><th>Deductions</th><th>Amount</th></tr>';

        $count = max(count($config['earnings']), count($config['deductions']));
        for ($index = 0; $index < $count; $index++) {
            $earning = $config['earnings'][$index] ?? [];
            $deduction = $config['deductions'][$index] ?? [];
            $html .= '<tr><td>' . $this->escape((string) ($earning['label'] ?? ''))
                . '</td><td class="amount">' . $this->formatAmount($earning['value'] ?? '', $config['currency'])
                . '</td><td>' . $this->escape((string) ($deduction['label'] ?? ''))
                . '</td><td class="amount">' . $this->formatAmount($deduction['value'] ?? '', $config['currency']) . '</td></tr>';
        }

        foreach ($config['summary'] as $row) {
            $html .= '<tr class="summary"><td>' . $this->escape((string) ($row['earning_label'] ?? ''))
                . '</td><td class="amount">' . $this->formatAmount($row['earning_value'] ?? '', $config['currency'])
                . '</td><td>' . $this->escape((string) ($row['deduction_label'] ?? ''))
                . '</td><td class="amount">' . $this->formatAmount($row['deduction_value'] ?? '', $config['currency']) . '</td></tr>';
        }

        return $html . '</table><p class="footer">'
            . $this->escape((string) ($config['footer'] ?? $this->defaultFooter())) . '</p>';
    }

    private function normalizeEmployeeDetails(array $details, array $employee): array
    {
        if ($details !== []) {
            foreach ($details as $detail) {
                if (!is_array($detail) || !array_key_exists('label', $detail) || !array_key_exists('value', $detail)) {
                    throw new InvalidArgumentException('Each employee detail must contain label and value.');
                }
            }
            return $details;
        }

        return [
            ['label' => 'Employee Name', 'value' => $employee['name'] ?? ''],
            ['label' => 'Employee ID', 'value' => $employee['id'] ?? ''],
            ['label' => 'DOJ', 'value' => $employee['doj'] ?? ''],
            ['label' => 'Paid Days', 'value' => $employee['paid_days'] ?? ''],
            ['label' => 'Location', 'value' => $employee['location'] ?? ''],
            ['label' => 'UAN', 'value' => $employee['uan'] ?? ''],
            ['label' => 'Department', 'value' => $employee['department'] ?? ''],
            ['label' => 'ESI', 'value' => $employee['esi'] ?? ''],
            ['label' => 'Designation', 'value' => $employee['designation'] ?? ''],
            ['label' => 'PAN Number', 'value' => $employee['pan'] ?? ''],
        ];
    }

    private function buildEmployeeDetails(array $details): string
    {
        $html = '';
        foreach (array_chunk($details, 2) as $detailPair) {
            $left = $detailPair[0] ?? ['label' => '', 'value' => ''];
            $right = $detailPair[1] ?? ['label' => '', 'value' => ''];
            $html .= '<tr><td class="label">' . $this->escape((string) ($left['label'] ?? ''))
                . '</td><td>' . $this->escape((string) ($left['value'] ?? ''))
                . '</td><td class="label">' . $this->escape((string) ($right['label'] ?? ''))
                . '</td><td>' . $this->escape((string) ($right['value'] ?? '')) . '</td></tr>';
        }
        return $html;
    }

    private function buildSideTable(array $rows, string $heading, string $currency): string
    {
        $html = '<table class="payslip"><tr class="section"><th>' . $this->escape($heading)
            . '</th><th>Amount</th></tr>';
        foreach ($rows as $row) {
            $html .= '<tr><td>' . $this->escape((string) ($row['label'] ?? '')) . '</td><td class="amount">'
                . $this->formatAmount($row['value'] ?? '', $currency) . '</td></tr>';
        }
        return $html . '</table>';
    }

    private function buildSummary(array $rows, string $currency): string
    {
        $html = '';
        foreach ($rows as $row) {
            $html .= '<tr class="summary"><td>' . $this->escape((string) ($row['label'] ?? ''))
                . '</td><td class="amount">' . $this->formatAmount($row['value'] ?? '', $currency) . '</td></tr>';
        }
        return $html;
    }

    private function formatAmount($value, string $currency): string
    {
        if ($value === '') {
            return '';
        }
        return $this->escape(($currency !== '' ? $currency . ' ' : '') . (string) $value);
    }

    private function defaultFooter(): string
    {
        return '*This is a Computer generated statement and does not require any signature or stamp.';
    }

    private function buildTable(array $columns, array $rows, string $currency): string
    {
        $html = '<table><thead><tr>';
        foreach ($columns as $column) {
            $column = is_array($column) ? $column : ['key' => (string) $column, 'label' => (string) $column];
            $html .= '<th style="text-align:' . $this->align($column['align'] ?? 'left') . '">'
                . $this->escape((string) ($column['label'] ?? $column['key'])) . '</th>';
        }
        $html .= '</tr></thead><tbody>';

        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new InvalidArgumentException('Each payslip row must be an array.');
            }
            $html .= '<tr>';
            foreach ($columns as $column) {
                $column = is_array($column) ? $column : ['key' => (string) $column];
                $value = $row[$column['key'] ?? ''] ?? '';
                if (($column['key'] ?? '') === 'value' && $currency !== '' && $value !== '') {
                    $value = $currency . ' ' . $value;
                }
                $html .= '<td style="text-align:' . $this->align($column['align'] ?? 'left') . '">'
                    . $this->escape((string) $value) . '</td>';
            }
            $html .= '</tr>';
        }

        return $html . '</tbody></table>';
    }

    private function buildLogo(string $logoPath): string
    {
        if ($logoPath === '') {
            return '';
        }
        if (!is_file($logoPath) || !is_readable($logoPath)) {
            throw new InvalidArgumentException("Logo file not found or unreadable: {$logoPath}");
        }

        $mime = mime_content_type($logoPath);
        if (!in_array($mime, ['image/png', 'image/jpeg', 'image/gif', 'image/svg+xml'], true)) {
            throw new InvalidArgumentException('Logo must be a PNG, JPEG, GIF, or SVG image.');
        }

        return '<img src="data:' . $mime . ';base64,' . base64_encode((string) file_get_contents($logoPath))
            . '" alt="Company logo">';
    }

    private function defaultCss(array $fontSizes): string
    {
        $body = $this->cssNumber($fontSizes['body']);
        $company = $this->cssNumber($fontSizes['company_name']);
        $title = $this->cssNumber($fontSizes['title']);
        $table = $this->cssNumber($fontSizes['table']);
        $footer = $this->cssNumber($fontSizes['footer']);

        return '@page{margin:18mm 12mm 16mm}body{font-family:DejaVu Sans,sans-serif;font-size:'
            . $body . 'px;color:#111}'
            . '.company-header{width:86%;margin:0 auto;border:1px solid #111;border-collapse:collapse;height:62px}'
            . '.company-header td{border:0;vertical-align:middle}.company-logo{width:82px;text-align:center}'
            . '.company-logo img{max-width:58px;max-height:45px;vertical-align:middle}'
            . '.company-name{text-align:center;font-size:' . $company . 'px;font-weight:bold;padding:0 8px}'
            . '.period{width:100%;border:1px solid #111;border-collapse:collapse;margin-top:0;height:34px}'
            . '.period td{text-align:center;vertical-align:middle;font-size:' . $title . 'px}'
            . '.payslip{width:100%;border-collapse:collapse;table-layout:fixed}'
            . '.payslip td,.payslip th{border:1px solid #111;padding:5px 7px;height:18px;font-size:' . $table . 'px}'
            . '.payslip td:nth-child(1),.payslip th:nth-child(1){width:22%}'
            . '.payslip td:nth-child(2),.payslip th:nth-child(2){width:28%}'
            . '.payslip td:nth-child(3),.payslip th:nth-child(3){width:22%}'
            . '.payslip td:nth-child(4),.payslip th:nth-child(4){width:28%}'
            . '.payslip .label{font-weight:normal}.payslip .section th{text-align:left;font-weight:bold}'
            . '.payslip .section th:nth-child(2),.payslip .section th:nth-child(4){text-align:right}'
            . '.payslip .amount{text-align:right}.payslip .summary{font-weight:bold}'
            . '.details-title{padding:0!important;border:0!important;height:0!important}'
            . '.footer{margin-top:78px;font-size:' . $footer . 'px}.employee{padding:10px;line-height:1.6}'
            . 'table{width:100%;border-collapse:collapse}th,td{border:1px solid #111;padding:7px}';
    }

    private function cssNumber(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    private function align(string $align): string
    {
        return in_array($align, ['left', 'center', 'right'], true) ? $align : 'left';
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function normalizeFileName(string $fileName): string
    {
        $fileName = preg_replace('/[^A-Za-z0-9._-]+/', '_', $fileName) ?: 'payslip';
        return str_ends_with(strtolower($fileName), '.pdf') ? $fileName : $fileName . '.pdf';
    }
}
