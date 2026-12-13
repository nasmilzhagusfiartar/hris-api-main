<?php

namespace App\Exports;

use App\Exports\Concerns\AppliesStandardReportLayout;
use App\Exports\Concerns\EscapesSpreadsheetFormulas;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;

class PayrollRecapSummarySheet extends DefaultValueBinder implements FromArray, ShouldAutoSize, WithCustomValueBinder, WithEvents, WithStrictNullComparison, WithTitle
{
    use AppliesStandardReportLayout;
    use EscapesSpreadsheetFormulas;

    /**
     * @param  array<string, mixed>  $report
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        private array $report,
        private array $meta = []
    ) {}

    public function title(): string
    {
        return 'Ringkasan';
    }

    public function array(): array
    {
        $summary = $this->report['summary'] ?? [];
        $activePeriod = $this->report['active_period'] ?? [];
        $employees = $this->report['employees'] ?? [];
        $statusRaw = strtolower((string) ($activePeriod['status'] ?? ''));
        $statusLabel = match ($statusRaw) {
            'paid' => 'Dibayar',
            'processing' => 'Diproses',
            'pending', 'draft' => 'Draft',
            default => empty($employees) ? 'Belum Dibuat' : ucfirst($statusRaw),
        };

        $rows = [
            ['RINGKASAN PAYROLL', 'NILAI', '', '', ''],
            ['Jumlah Karyawan', (int) ($summary['total_employees_paid'] ?? 0), '', '', ''],
            ['Total Gaji Pokok', (float) ($summary['total_base_salary'] ?? 0), '', '', ''],
            ['Total Potongan', (float) ($summary['total_deductions'] ?? 0), '', '', ''],
            ['Total Gaji Bersih', (float) ($summary['total_net_salary'] ?? 0), '', '', ''],
            ['Status', $statusLabel, '', '', ''],
            ['', '', '', '', ''],
            ['Lokasi', 'Jumlah Karyawan', 'Total Gaji Pokok', 'Total Potongan', 'Total Gaji Bersih'],
        ];

        $byLocation = $this->report['by_location'] ?? [];
        if (empty($byLocation)) {
            $rows[] = ['Belum ada data payroll untuk periode ini.', '', '', '', ''];
        } else {
            foreach ($byLocation as $loc) {
                $rows[] = [
                    (string) ($loc['location'] ?? '—'),
                    (int) ($loc['employees_count'] ?? 0),
                    (float) ($loc['total_base_salary'] ?? 0),
                    (float) ($loc['total_deductions'] ?? 0),
                    (float) ($loc['total_net_salary'] ?? 0),
                ];
            }
        }

        return $rows;
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $byLocation = $this->report['by_location'] ?? [];
                $locCount = count($byLocation);

                $periodStr = $this->meta['period_label'] ?? ($this->report['active_period']['label'] ?? '—');
                $payDateStr = $this->meta['pay_date_label'] ?? '—';

                $this->applyStandardTitleBlock(
                    $sheet,
                    'REKAP GAJI KARYAWAN',
                    'E',
                    $this->meta,
                    "Periode: {$periodStr} | Tanggal Gajian: {$payDateStr}",
                    'Filter: '.($this->meta['filter_summary'] ?? 'Lokasi: Semua Lokasi'),
                    false
                );

                // Summary box: rows 8..13 (after 7 inserted rows)
                $sheet->getStyle('A8:B8')->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'size' => 10],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::BRAND_RED]],
                ]);
                $sheet->getStyle('C8:E8')->applyFromArray([
                    'fill' => ['fillType' => Fill::FILL_NONE],
                ]);
                $sheet->getStyle('B9')->getNumberFormat()->setFormatCode(self::INTEGER_FORMAT);
                $sheet->getStyle('B10:B12')->getNumberFormat()->setFormatCode(self::CURRENCY_FORMAT);
                $sheet->getStyle('B9:B13')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
                $sheet->getStyle('A12:B12')->getFont()->setBold(true);
                $this->applyTableBorders($sheet, 'A8', 'B13');

                // Location recap header at row 15
                $sheet->getStyle('A15:E15')->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'size' => 10],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::NEUTRAL_HEADER]],
                    'alignment' => [
                        'horizontal' => Alignment::HORIZONTAL_CENTER,
                        'vertical' => Alignment::VERTICAL_CENTER,
                    ],
                ]);
                $sheet->getRowDimension(15)->setRowHeight(22);

                if ($locCount > 0) {
                    $firstLocRow = 16;
                    $lastLocRow = 15 + $locCount;
                    $totalRow = $lastLocRow + 1;

                    $sheet->getStyle("B{$firstLocRow}:B{$lastLocRow}")->getNumberFormat()->setFormatCode(self::INTEGER_FORMAT);
                    $sheet->getStyle("B{$firstLocRow}:B{$lastLocRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                    $sheet->getStyle("C{$firstLocRow}:E{$lastLocRow}")->getNumberFormat()->setFormatCode(self::CURRENCY_FORMAT);
                    $sheet->getStyle("C{$firstLocRow}:E{$lastLocRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);

                    $sheet->setCellValue("A{$totalRow}", 'TOTAL');
                    $sheet->getCell("B{$totalRow}")->setValue("=SUM(B{$firstLocRow}:B{$lastLocRow})");
                    $sheet->getCell("C{$totalRow}")->setValue("=SUM(C{$firstLocRow}:C{$lastLocRow})");
                    $sheet->getCell("D{$totalRow}")->setValue("=SUM(D{$firstLocRow}:D{$lastLocRow})");
                    $sheet->getCell("E{$totalRow}")->setValue("=SUM(E{$firstLocRow}:E{$lastLocRow})");

                    $sheet->getStyle("B{$totalRow}")->getNumberFormat()->setFormatCode(self::INTEGER_FORMAT);
                    $sheet->getStyle("B{$totalRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                    $sheet->getStyle("C{$totalRow}:E{$totalRow}")->getNumberFormat()->setFormatCode(self::CURRENCY_FORMAT);
                    $sheet->getStyle("C{$totalRow}:E{$totalRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);

                    $this->applyTableBorders($sheet, 'A15', "E{$totalRow}");
                    $this->styleTotalRow($sheet, $totalRow, 'E');
                } else {
                    $sheet->mergeCells('A16:E16');
                    $sheet->getStyle('A16')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                    $sheet->getStyle('A16')->getFont()->setItalic(true);
                    $this->applyTableBorders($sheet, 'A15', 'E16');
                }
            },
        ];
    }
}
