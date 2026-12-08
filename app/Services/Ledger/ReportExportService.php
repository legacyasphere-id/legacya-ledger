<?php

namespace App\Services\Ledger;

use App\Exceptions\DomainValidationException;
use App\Models\Tenant;
use Illuminate\Support\Str;

class ReportExportService
{
    public const SUPPORTED_REPORTS = [
        'profit-loss',
        'balance-sheet',
        'trial-balance',
        'general-ledger',
        'cash-flow',
    ];

    public function __construct(
        private readonly FinancialReportService $reports,
        private readonly PdfDocumentBuilder $pdfBuilder,
    ) {
    }

    /**
     * @param array<string, mixed> $params
     * @return array{content: string, content_type: string, filename: string}
     */
    public function export(Tenant $tenant, string $report, string $format, array $params): array
    {
        $reportKey = strtolower(trim($report));
        if (! in_array($reportKey, self::SUPPORTED_REPORTS, true)) {
            throw new DomainValidationException("Jenis laporan {$report} tidak didukung untuk ekspor.");
        }

        $fmt = strtolower(trim($format));
        if (! in_array($fmt, ['csv', 'pdf'], true)) {
            throw new DomainValidationException('Format ekspor hanya mendukung csv atau pdf.', [
                'format' => ['Pilih format=csv atau format=pdf.'],
            ]);
        }

        $dataset = $this->buildNormalizedDataset($tenant, $reportKey, $params);
        $slug = Str::slug($tenant->slug ?: $tenant->name) ?: 'workspace';
        $dateSuffix = now()->format('Ymd');

        if ($fmt === 'csv') {
            return [
                'content' => $this->renderCsv($dataset),
                'content_type' => 'text/csv; charset=UTF-8',
                'filename' => "legacya-{$slug}-{$reportKey}-{$dateSuffix}.csv",
            ];
        }

        return [
            'content' => $this->renderPdf($dataset),
            'content_type' => 'application/pdf',
            'filename' => "legacya-{$slug}-{$reportKey}-{$dateSuffix}.pdf",
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array{title: string, subtitle: string, headers: array<int, string>, rows: array<int, array<int, string|int>>}
     */
    private function buildNormalizedDataset(Tenant $tenant, string $reportKey, array $params): array
    {
        $standard = strtoupper($tenant->accounting_standard ?: 'psak');
        $currency = strtoupper($tenant->base_currency ?: 'IDR');
        $from = (string) ($params['from'] ?? now()->startOfMonth()->toDateString());
        $to = (string) ($params['to'] ?? now()->endOfMonth()->toDateString());
        $asOf = (string) ($params['as_of'] ?? now()->toDateString());

        if ($reportKey === 'profit-loss') {
            $data = $this->reports->profitLoss($tenant->id, $from, $to);
            $rows = [];
            foreach ($data['revenue']['accounts'] as $acc) {
                $rows[] = ['Revenue', $acc['code'], $acc['name'], (int) $acc['amount']];
            }
            $rows[] = ['Subtotal', '', 'Total Revenue', (int) $data['total_revenue']];

            foreach ($data['cogs']['accounts'] as $acc) {
                $rows[] = ['COGS', $acc['code'], $acc['name'], (int) $acc['amount']];
            }
            $rows[] = ['Subtotal', '', 'Total COGS', (int) $data['total_cogs']];
            $rows[] = ['Subtotal', '', 'Gross Profit', (int) $data['gross_profit']];

            foreach ($data['expenses']['accounts'] as $acc) {
                $rows[] = ['Expense', $acc['code'], $acc['name'], (int) $acc['amount']];
            }
            $rows[] = ['Subtotal', '', 'Total Operating Expenses', (int) $data['total_expenses']];
            $rows[] = ['Total', '', 'Net Income', (int) $data['net_income']];

            return [
                'title' => "{$tenant->name} - Profit & Loss ({$standard})",
                'subtitle' => "Workspace: {$tenant->slug} | Currency: {$currency} | Period: {$from} to {$to}",
                'headers' => ['Section', 'Account Code', 'Account Name', "Amount ({$currency})"],
                'rows' => $rows,
            ];
        }

        if ($reportKey === 'balance-sheet') {
            $data = $this->reports->balanceSheet($tenant->id, $asOf);
            $rows = [];
            foreach ($data['assets']['accounts'] as $acc) {
                $rows[] = ['Asset', $acc['code'], $acc['name'], (int) $acc['amount']];
            }
            $rows[] = ['Subtotal', '', 'Total Assets', (int) $data['total_assets']];

            foreach ($data['liabilities']['accounts'] as $acc) {
                $rows[] = ['Liability', $acc['code'], $acc['name'], (int) $acc['amount']];
            }
            $rows[] = ['Subtotal', '', 'Total Liabilities', (int) $data['total_liabilities']];

            foreach ($data['equity']['accounts'] as $acc) {
                $rows[] = ['Equity', $acc['code'], $acc['name'], (int) $acc['amount']];
            }
            $rows[] = ['Equity', '', 'Current Period Earnings', (int) $data['equity']['current_earnings']];
            $rows[] = ['Subtotal', '', 'Total Equity', (int) $data['total_equity']];
            $rows[] = ['Total', '', 'Total Liabilities + Equity', (int) $data['liabilities_and_equity']];
            $rows[] = ['Check', '', $data['is_balanced'] ? 'BALANCED' : 'UNBALANCED', (int) $data['discrepancy']];

            return [
                'title' => "{$tenant->name} - Balance Sheet ({$standard})",
                'subtitle' => "Workspace: {$tenant->slug} | Currency: {$currency} | As Of: {$asOf}",
                'headers' => ['Section', 'Account Code', 'Account Name', "Amount ({$currency})"],
                'rows' => $rows,
            ];
        }

        if ($reportKey === 'trial-balance') {
            $data = $this->reports->trialBalance($tenant->id, $asOf);
            $rows = [];
            foreach ($data['accounts'] as $acc) {
                $rows[] = [
                    strtoupper((string) $acc['type']),
                    $acc['code'],
                    $acc['name'],
                    (int) $acc['debit'],
                    (int) $acc['credit'],
                    (int) $acc['net_balance'],
                ];
            }
            $rows[] = [
                'TOTAL',
                '',
                $data['is_balanced'] ? 'Trial Balance Totals (BALANCED)' : 'Trial Balance Totals (UNBALANCED)',
                (int) $data['total_debit'],
                (int) $data['total_credit'],
                (int) $data['net_balance_sum'],
            ];

            return [
                'title' => "{$tenant->name} - Trial Balance ({$standard})",
                'subtitle' => "Workspace: {$tenant->slug} | Currency: {$currency} | As Of: {$asOf}",
                'headers' => ['Type', 'Code', 'Account Name', "Debit ({$currency})", "Credit ({$currency})", "Net ({$currency})"],
                'rows' => $rows,
            ];
        }

        if ($reportKey === 'general-ledger') {
            $accountId = trim((string) ($params['account_id'] ?? ''));
            if ($accountId === '') {
                throw new DomainValidationException('Parameter account_id wajib disertakan untuk ekspor General Ledger.', [
                    'account_id' => ['Pilih account_id COA workspace.'],
                ]);
            }

            $data = $this->reports->generalLedger($tenant->id, $accountId, $from, $to);
            $acc = $data['account'];
            $rows = [
                [$from, 'OPENING', 'opening', 'Opening Balance', 0, 0, (int) $data['opening_balance']],
            ];

            foreach ($data['lines'] as $line) {
                $rows[] = [
                    (string) $line['entry_date'],
                    (string) $line['entry_no'],
                    (string) $line['source_type'],
                    (string) ($line['description'] ?: $line['memo'] ?: ''),
                    (int) $line['debit'],
                    (int) $line['credit'],
                    (int) $line['running_balance'],
                ];
            }

            $rows[] = [$to, 'CLOSING', 'closing', 'Closing Balance', 0, 0, (int) $data['closing_balance']];

            return [
                'title' => "{$tenant->name} - General Ledger {$acc['code']} {$acc['name']} ({$standard})",
                'subtitle' => "Workspace: {$tenant->slug} | Currency: {$currency} | Period: {$from} to {$to}",
                'headers' => ['Date', 'Entry No', 'Source', 'Description', "Debit ({$currency})", "Credit ({$currency})", "Running ({$currency})"],
                'rows' => $rows,
            ];
        }

        // cash-flow
        $data = $this->reports->cashFlow($tenant->id, $from, $to);

        return [
            'title' => "{$tenant->name} - Cash Flow Summary ({$standard})",
            'subtitle' => "Workspace: {$tenant->slug} | Currency: {$currency} | Period: {$from} to {$to}",
            'headers' => ['Metric', 'Code Range', 'Description', "Amount ({$currency})"],
            'rows' => [
                ['Opening', '1101-1102', 'Opening Cash & Bank Balance', (int) $data['opening_cash']],
                ['Inflows', '1101-1102', 'Cash Inflows (Debits)', (int) $data['inflows']],
                ['Outflows', '1101-1102', 'Cash Outflows (Credits)', (int) $data['outflows']],
                ['Net', '1101-1102', 'Net Cash Change', (int) $data['net_cash_change']],
                ['Closing', '1101-1102', 'Closing Cash & Bank Balance', (int) $data['closing_cash']],
            ],
        ];
    }

    /**
     * @param array{title: string, subtitle: string, headers: array<int, string>, rows: array<int, array<int, string|int>>} $dataset
     */
    private function renderCsv(array $dataset): string
    {
        $fp = fopen('php://temp', 'r+');
        if ($fp === false) {
            throw new DomainValidationException('Gagal membuka stream CSV sementara.');
        }

        fputcsv($fp, [$this->sanitizeCsvCell($dataset['title'])]);
        fputcsv($fp, [$this->sanitizeCsvCell($dataset['subtitle'])]);
        fputcsv($fp, []);
        fputcsv($fp, array_map([$this, 'sanitizeCsvCell'], $dataset['headers']));

        foreach ($dataset['rows'] as $row) {
            $safeRow = array_map(
                fn ($cell): string|int => is_int($cell) ? $cell : $this->sanitizeCsvCell((string) $cell),
                $row,
            );
            fputcsv($fp, $safeRow);
        }

        rewind($fp);
        $csv = (string) stream_get_contents($fp);
        fclose($fp);

        return $csv;
    }

    /**
     * Guards against CSV spreadsheet formula injection on untrusted string fields.
     */
    private function sanitizeCsvCell(string $value): string
    {
        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$value;
        }

        return $value;
    }

    /**
     * @param array{title: string, subtitle: string, headers: array<int, string>, rows: array<int, array<int, string|int>>} $dataset
     */
    private function renderPdf(array $dataset): string
    {
        $lines = [];
        $lines[] = implode(' | ', array_map(static fn (string $h): string => str_pad(substr($h, 0, 22), 14), $dataset['headers']));
        $lines[] = str_repeat('-', 88);

        foreach ($dataset['rows'] as $row) {
            $formattedCells = [];
            foreach ($row as $idx => $cell) {
                if (is_int($cell)) {
                    $formattedCells[] = str_pad(number_format($cell, 0, '.', ','), 15, ' ', STR_PAD_LEFT);
                } else {
                    $width = $idx === 2 ? 32 : 12;
                    $formattedCells[] = str_pad(substr((string) $cell, 0, $width), $width);
                }
            }
            $lines[] = implode(' ', $formattedCells);
        }

        return $this->pdfBuilder->build($dataset['title'], $dataset['subtitle'], $lines);
    }
}
