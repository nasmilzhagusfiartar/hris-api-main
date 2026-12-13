<?php

namespace App\Exports;

use App\Exports\Concerns\AppliesStandardReportLayout;
use App\Exports\Concerns\EscapesSpreadsheetFormulas;
use Carbon\Carbon;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;

class EmployeeDataReportExport extends DefaultValueBinder implements FromArray, ShouldAutoSize, WithCustomValueBinder, WithEvents, WithHeadings, WithStrictNullComparison, WithTitle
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
        return 'Data Karyawan';
    }

    public function headings(): array
    {
        return [
            'No',
            'Kode',
            'Nama',
            'Lokasi',
            'Department',
            'Jabatan',
            'Jenis Karyawan',
            'Status',
            'Tanggal Masuk',
        ];
    }

    public function array(): array
    {
        $rows = [];
        foreach (array_values($this->report['employees'] ?? []) as $idx => $emp) {
            $dept = trim((string) ($emp['department'] ?? ''));
            if ($dept === '' || strtolower($dept) === 'unassigned') {
                $dept = '—';
            }

            $startDateCell = '—';
            if (! empty($emp['start_date_iso'])) {
                try {
                    $startDateCell = ExcelDate::PHPToExcel(Carbon::parse($emp['start_date_iso'])->startOfDay());
                } catch (\Throwable) {
                    $startDateCell = (string) ($emp['start_date'] ?? '—');
                }
            } elseif (! empty($emp['start_date']) && $emp['start_date'] !== '—') {
                $startDateCell = (string) $emp['start_date'];
            }

            $rows[] = [
                $idx + 1,
                (string) ($emp['code'] ?? '—'),
                (string) ($emp['name'] ?? '—'),
                (string) ($emp['location'] ?? '—'),
                $dept,
                (string) ($emp['job_title'] ?? '—'),
                (string) ($emp['employment_type'] ?? '—'),
                (string) ($emp['status'] ?? '—'),
                $startDateCell,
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

                $this->applyStandardTitleBlock(
                    $sheet,
                    'DAFTAR DATA KARYAWAN',
                    'I',
                    $this->meta,
                    'Tanggal Cetak: '.($this->meta['printed_date_id'] ?? \App\Helpers\IndonesianDateHelper::formatDate()),
                    'Filter: '.($this->meta['filter_summary'] ?? 'Lokasi: Semua Lokasi | Status: Aktif')
                );

                $firstDataRow = 9;
                $lastDataRow = $firstDataRow + $dataCount - 1;

                if ($dataCount > 0) {
                    $sheet->getStyle("A{$firstDataRow}:A{$lastDataRow}")
                        ->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                    $sheet->getStyle("H{$firstDataRow}:H{$lastDataRow}")
                        ->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                    $sheet->getStyle("I{$firstDataRow}:I{$lastDataRow}")
                        ->getNumberFormat()->setFormatCode(self::DATE_FORMAT);
                    $sheet->getStyle("I{$firstDataRow}:I{$lastDataRow}")
                        ->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

                    $this->applyTableBorders($sheet, 'A8', "I{$lastDataRow}");
                    $summaryStart = $lastDataRow + 2;
                } else {
                    $sheet->setCellValue('A9', 'Tidak ada data karyawan untuk filter yang dipilih.');
                    $sheet->mergeCells('A9:I9');
                    $sheet->getStyle('A9')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                    $sheet->getStyle('A9')->getFont()->setItalic(true);
                    $this->applyTableBorders($sheet, 'A8', 'I9');
                    $summaryStart = 11;
                }

                // Small summary by employment type
                $typeSummary = $this->report['by_employment_type'] ?? [];
                if (! empty($typeSummary)) {
                    $sheet->setCellValue("A{$summaryStart}", 'Ringkasan per Jenis Karyawan');
                    $sheet->setCellValue("C{$summaryStart}", 'Jumlah');
                    $sheet->mergeCells("A{$summaryStart}:B{$summaryStart}");
                    $sheet->getStyle("A{$summaryStart}:C{$summaryStart}")->applyFromArray([
                        'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'size' => 9.5],
                        'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::NEUTRAL_HEADER]],
                    ]);
                    $sheet->getStyle("C{$summaryStart}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

                    $r = $summaryStart + 1;
                    $sumFirst = $r;
                    foreach ($typeSummary as $item) {
                        $sheet->setCellValue("A{$r}", (string) ($item['type'] ?? '—'));
                        $sheet->mergeCells("A{$r}:B{$r}");
                        $sheet->setCellValue("C{$r}", (int) ($item['total'] ?? $item['count'] ?? 0));
                        $sheet->getStyle("C{$r}")->getNumberFormat()->setFormatCode(self::INTEGER_FORMAT);
                        $sheet->getStyle("C{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                        $r++;
                    }
                    $sumLast = $r - 1;

                    // TOTAL row
                    $sheet->setCellValue("A{$r}", 'TOTAL');
                    $sheet->mergeCells("A{$r}:B{$r}");
                    $sheet->getCell("C{$r}")->setValue("=SUM(C{$sumFirst}:C{$sumLast})");
                    $sheet->getStyle("C{$r}")->getNumberFormat()->setFormatCode(self::INTEGER_FORMAT);
                    $sheet->getStyle("C{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                    $this->applyTableBorders($sheet, "A{$summaryStart}", "C{$r}");
                    $this->styleTotalRow($sheet, $r, 'C');
                }
            },
        ];
    }
}
