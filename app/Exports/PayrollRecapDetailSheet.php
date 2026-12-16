<?php

namespace App\Exports;

use App\Exports\Concerns\AppliesStandardReportLayout;
use App\Exports\Concerns\EscapesSpreadsheetFormulas;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Style\Alignment;

class PayrollRecapDetailSheet extends DefaultValueBinder implements FromArray, ShouldAutoSize, WithCustomValueBinder, WithEvents, WithHeadings, WithStrictNullComparison, WithTitle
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
        return 'Rincian';
    }

    public function headings(): array
    {
        return [
            'No',
            'Kode',
            'Nama',
            'Lokasi',
            'Jabatan',
            'Hari Kerja',
            'Hadir',
            'Alfa',
            'Gaji Pokok',
            'Potongan',
            'Gaji Bersih',
            'Status',
        ];
    }

    public function array(): array
    {
        $rows = [];
        $no = 0;

        foreach ($this->report['employees'] ?? [] as $emp) {
            $no++;
            $empSt = strtolower((string) ($emp['status'] ?? 'pending'));
            $empStLabel = match ($empSt) {
                'paid' => 'Dibayar',
                'processing' => 'Diproses',
                default => 'Draft',
            };
            $accountStatus = (string) ($emp['employee_account_status'] ?? 'active');
            $empName = (string) ($emp['name'] ?? '—');
            if ($accountStatus === 'deleted') {
                $empName .= ' (Dihapus)';
            } elseif ($accountStatus === 'inactive') {
                $empName .= ' (Nonaktif)';
            }

            $rows[] = [
                $no,
                (string) ($emp['code'] ?? '—'),
                $empName,
                (string) ($emp['location'] ?? '—'),
                (string) ($emp['job_title'] ?? '—'),
                (int) ($emp['working_days'] ?? 0),
                (int) ($emp['attended_days'] ?? 0),
                (int) ($emp['absent_days'] ?? 0),
                (float) ($emp['base_salary'] ?? 0),
                (float) ($emp['deductions'] ?? 0),
                (float) ($emp['net_salary'] ?? 0),
                $empStLabel,
            ];
        }

        return $rows;
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $employees = $this->report['employees'] ?? [];
                $dataCount = count($employees);

                $periodStr = $this->meta['period_label'] ?? ($this->report['active_period']['label'] ?? '—');
                $payDateStr = $this->meta['pay_date_label'] ?? '—';

                $this->applyStandardTitleBlock(
                    $sheet,
                    'REKAP GAJI KARYAWAN — RINCIAN',
                    'L',
                    $this->meta,
                    "Periode: {$periodStr} | Tanggal Gajian: {$payDateStr}",
                    'Filter: '.($this->meta['filter_summary'] ?? 'Lokasi: Semua Lokasi')
                );

                $firstDataRow = 9;
                $lastDataRow = $firstDataRow + $dataCount - 1;

                if ($dataCount > 0) {
                    $sheet->getStyle("A{$firstDataRow}:A{$lastDataRow}")
                        ->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                    $sheet->getStyle("F{$firstDataRow}:H{$lastDataRow}")
                        ->getNumberFormat()->setFormatCode(self::INTEGER_FORMAT);
                    $sheet->getStyle("F{$firstDataRow}:H{$lastDataRow}")
                        ->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                    $sheet->getStyle("I{$firstDataRow}:K{$lastDataRow}")
                        ->getNumberFormat()->setFormatCode(self::CURRENCY_FORMAT);
                    $sheet->getStyle("I{$firstDataRow}:K{$lastDataRow}")
                        ->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
                    $sheet->getStyle("L{$firstDataRow}:L{$lastDataRow}")
                        ->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

                    $totalRow = $lastDataRow + 1;
                    $sheet->setCellValue("A{$totalRow}", 'TOTAL');
                    $sheet->mergeCells("A{$totalRow}:E{$totalRow}");
                    $sheet->getStyle("A{$totalRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);

                    foreach (['F', 'G', 'H'] as $col) {
                        $this->writeFormula($sheet, "{$col}{$totalRow}", "=SUM({$col}{$firstDataRow}:{$col}{$lastDataRow})");
                        $sheet->getStyle("{$col}{$totalRow}")->getNumberFormat()->setFormatCode(self::INTEGER_FORMAT);
                        $sheet->getStyle("{$col}{$totalRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                    }
                    foreach (['I', 'J', 'K'] as $col) {
                        $this->writeFormula($sheet, "{$col}{$totalRow}", "=SUM({$col}{$firstDataRow}:{$col}{$lastDataRow})");
                        $sheet->getStyle("{$col}{$totalRow}")->getNumberFormat()->setFormatCode(self::CURRENCY_FORMAT);
                        $sheet->getStyle("{$col}{$totalRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
                    }
                    $sheet->setCellValue("L{$totalRow}", '');

                    $this->applyTableBorders($sheet, 'A8', "L{$totalRow}");
                    $this->styleTotalRow($sheet, $totalRow, 'L');
                } else {
                    $sheet->setCellValue('A9', 'Belum ada data payroll untuk periode ini.');
                    $sheet->mergeCells('A9:L9');
                    $sheet->getStyle('A9')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                    $sheet->getStyle('A9')->getFont()->setItalic(true);
                    $this->applyTableBorders($sheet, 'A8', 'L9');
                }
            },
        ];
    }
}
