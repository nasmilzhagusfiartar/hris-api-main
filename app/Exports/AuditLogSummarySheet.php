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

class AuditLogSummarySheet extends DefaultValueBinder implements FromArray, ShouldAutoSize, WithCustomValueBinder, WithEvents, WithStrictNullComparison, WithTitle
{
    use AppliesStandardReportLayout;
    use EscapesSpreadsheetFormulas;

    /**
     * @param  array<string, mixed>  $summary
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        private array $summary,
        private array $meta = []
    ) {}

    public function title(): string
    {
        return 'Ringkasan';
    }

    public function array(): array
    {
        $rows = [
            ['RINGKASAN AUDIT LOG', 'JUMLAH'],
            ['Total Aktivitas', (int) ($this->summary['total_events'] ?? 0)],
            ['Login Berhasil', (int) ($this->summary['login_success'] ?? 0)],
            ['Login Gagal', (int) ($this->summary['login_failed'] ?? 0)],
            ['Aktivitas MFA', (int) ($this->summary['mfa_events'] ?? 0)],
            ['Aksi Sensitif', (int) ($this->summary['sensitive_events'] ?? 0)],
            ['', ''],
            ['RINCIAN PER AKTIVITAS', 'JUMLAH'],
        ];

        foreach ($this->summary['by_activity'] ?? [] as $label => $count) {
            $rows[] = [(string) $label, (int) $count];
        }

        return $rows;
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $activityCount = count($this->summary['by_activity'] ?? []);

                $this->applyStandardTitleBlock(
                    $sheet,
                    'LAPORAN AUDIT LOG AKTIVITAS PENGGUNA',
                    'B',
                    $this->meta,
                    'Periode: '.($this->meta['period_label'] ?? 'Semua Tanggal'),
                    'Filter: '.($this->meta['filters_label'] ?? 'Tidak ada filter tambahan'),
                    false
                );

                // Summary table rows 8..13
                $sheet->getStyle('B9:B13')->getNumberFormat()->setFormatCode(self::INTEGER_FORMAT);
                $sheet->getStyle('B9:B13')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
                $this->applyTableBorders($sheet, 'A8', 'B13');

                // Activity breakdown header row 15
                $sheet->getStyle('A15:B15')->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'size' => 10],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::NEUTRAL_HEADER]],
                ]);
                $sheet->getRowDimension(15)->setRowHeight(22);

                if ($activityCount > 0) {
                    $firstActRow = 16;
                    $lastActRow = 15 + $activityCount;
                    $sheet->getStyle("B{$firstActRow}:B{$lastActRow}")->getNumberFormat()->setFormatCode(self::INTEGER_FORMAT);
                    $sheet->getStyle("B{$firstActRow}:B{$lastActRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);

                    $totalRow = $lastActRow + 1;
                    $sheet->setCellValue("A{$totalRow}", 'TOTAL');
                    $this->writeFormula($sheet, "B{$totalRow}", "=SUM(B{$firstActRow}:B{$lastActRow})");
                    $sheet->getStyle("B{$totalRow}")->getNumberFormat()->setFormatCode(self::INTEGER_FORMAT);
                    $sheet->getStyle("B{$totalRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);

                    $this->applyTableBorders($sheet, 'A15', "B{$totalRow}");
                    $this->styleTotalRow($sheet, $totalRow, 'B');
                } else {
                    $this->applyTableBorders($sheet, 'A15', 'B15');
                }
            },
        ];
    }
}
