<?php

require_once __DIR__ . '/../../utils/PayslipPdfHelper.php';
require_once __DIR__ . '/Payslip.php';

class PayslipPdf
{
    private $payslips;
    private $helper;

    public function __construct(?Payslip $payslips = null, ?PayslipPdfHelper $helper = null)
    {
        $this->payslips = $payslips ?: new Payslip();
        $this->helper = $helper ?: new PayslipPdfHelper();
    }

    public function respond($payslipId, $snapshotId = null): void
    {
        $data = $this->payslips->getSnapshotForPdf($payslipId, $snapshotId);
        $snapshot = $data['snapshot'];
        $earnings = [];
        $deductions = [];

        foreach ($data['lines'] as $line) {
            $pdfLine = ['label' => $line['line_name'], 'value' => $line['amount']];
            if ($line['line_type'] === 'EARNING') {
                $earnings[] = $pdfLine;
            } else {
                $deductions[] = $pdfLine;
            }
        }

        $period = new DateTimeImmutable($snapshot['payroll_period']);
        $earningTotal = (string)$snapshot['total_earnings'];
        $deductionTotal = (string)$snapshot['total_deductions'];
        $netPay = (string)$snapshot['net_pay'];
        $details = json_decode($snapshot['employee_details'], true, 512, JSON_THROW_ON_ERROR);

        // the image is present in the images folder under the document root
        $logoPath = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/\\') . '/images/logo.png';
        $config = [
            'company_name' => 'SHRI CHANDRA BULK CARGO SERVICES PVT. LTD',
            'month' => $period->format('F'),
            'year' => $period->format('Y'),
            'currency' => '',
            'title' => 'PAYSLIP',
            'font_sizes' => [
                'body' => 10,
                'company_name' => 16,
                'title' => 12,
                'table' => 10,
                'footer' => 10
            ],
            'logo_path' => is_file($logoPath) ? $logoPath : '',
            'employee_details' => $details,
            'earnings' => $earnings,
            'deductions' => $deductions,
            'summary' => [
                [
                    'earning_label' => 'Total Earnings',
                    'earning_value' => $earningTotal,
                    'deduction_label' => 'Total Deductions',
                    'deduction_value' => $deductionTotal
                ],
                [
                    'earning_label' => 'Gross Salary',
                    'earning_value' => $earningTotal,
                    'deduction_label' => '',
                    'deduction_value' => ''
                ],
                [
                    'earning_label' => 'Net Salary',
                    'earning_value' => $netPay,
                    'deduction_label' => '',
                    'deduction_value' => ''
                ]
            ]
        ];

        $fileName = sprintf(
            'payslip-%s-%s.pdf',
            preg_replace('/[^A-Za-z0-9._-]+/', '_', (string)$snapshot['employee_id']),
            $period->format('Y-m')
        );
        $this->helper->download($config, $fileName);
    }
}
