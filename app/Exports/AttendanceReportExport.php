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

class AttendanceReportExport extends DefaultValueBinder implements FromArray, ShouldAutoSize, WithCustomValueBinder, WithEvents, WithHeadings, WithStrictNullComparison, WithTitle
{
    use AppliesStandardReportLayout;
    use EscapesSpreadsheetFormulas;

    /**
     * @param  array<int, array<string, mixed>>  $employeesSummary
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        private array $employeesSummary,
        private array $meta = []
    ) {}

    public function title(): string
    {
        return 'Rekap Absensi';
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
            'Cuti',
            'Sakit',
            'Izin',
            'Alfa',
            'Lupa Check-out',
            'Persentase Kehadiran',
        ];
    }

    public function array(): array
    {
        $rows = [];
        foreach (array_values($this->employeesSummary) as $idx => $row) {
            $rate = $row['attendance_rate'] ?? null;
            // Store percentage as numeric decimal (e.g. 0.955 -> 95.5%), or '—' if denominator is 0
            $rateValue = $rate !== null ? round(((float) $rate) / 100, 4) : '—';

            $rows[] = [
                $idx + 1,
                (string) ($row['employee_code'] ?? '—'),
                (string) ($row['name'] ?? '—'),
                (string) ($row['location'] ?? '—'),
                (string) ($row['job_title'] ?? '—'),
                (int) ($row['working_days'] ?? 0),
                (int) ($row['present'] ?? 0),
                (int) ($row['leave'] ?? 0),
                (int) ($row['sick'] ?? 0),
                (int) ($row['permission'] ?? 0),
                (int) ($row['absent'] ?? 0),
                (int) ($row['incomplete_checkouts'] ?? 0),
                $rateValue,
            ];
        }

        return $rows;
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $dataCount = count($this->employeesSummary);

                $this->applyStandardTitleBlock(
                    $sheet,
                    (string) ($this->meta['report_title'] ?? 'REKAP ABSENSI KARYAWAN'),
                    'M',
                    $this->meta
                );

                $firstDataRow = 9;
                $lastDataRow = $firstDataRow + $dataCount - 1;

                if ($dataCount > 0) {
                    $sheet->getStyle("A{$firstDataRow}:A{$lastDataRow}")
                        ->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                    $sheet->getStyle("F{$firstDataRow}:L{$lastDataRow}")
                        ->getNumberFormat()->setFormatCode(self::INTEGER_FORMAT);
                    $sheet->getStyle("F{$firstDataRow}:L{$lastDataRow}")
                        ->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                    $sheet->getStyle("M{$firstDataRow}:M{$lastDataRow}")
                        ->getNumberFormat()->setFormatCode(self::PERCENT_FORMAT);
                    $sheet->getStyle("M{$firstDataRow}:M{$lastDataRow}")
                        ->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);

                    // TOTAL row using native Excel =SUM(...) formulas (written directly to worksheet)
                    $totalRow = $lastDataRow + 1;
                    $sheet->setCellValue("A{$totalRow}", 'TOTAL');
                    $sheet->mergeCells("A{$totalRow}:E{$totalRow}");
                    $sheet->getStyle("A{$totalRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);

                    foreach (['F', 'G', 'H', 'I', 'J', 'K', 'L'] as $col) {
                        $this->writeFormula($sheet, "{$col}{$totalRow}", "=SUM({$col}{$firstDataRow}:{$col}{$lastDataRow})");
                        $sheet->getStyle("{$col}{$totalRow}")->getNumberFormat()->setFormatCode(self::INTEGER_FORMAT);
                        $sheet->getStyle("{$col}{$totalRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                    }
                    $sheet->setCellValue("M{$totalRow}", '—');
                    $sheet->getStyle("M{$totalRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);

                    $this->applyTableBorders($sheet, 'A8', "M{$totalRow}");
                    $this->styleTotalRow($sheet, $totalRow, 'M');
                    $noteRow = $totalRow + 2;
                } else {
                    $sheet->setCellValue('A9', 'Tidak ada data absensi karyawan untuk periode ini.');
                    $sheet->mergeCells('A9:M9');
                    $sheet->getStyle('A9')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                    $sheet->getStyle('A9')->getFont()->setItalic(true);
                    $this->applyTableBorders($sheet, 'A8', 'M9');
                    $noteRow = 11;
                }

                // Formula footnote below table
                $sheet->setCellValue(
                    "A{$noteRow}",
                    'Catatan: Persentase Kehadiran = Hadir / (Hari Kerja - Cuti - Sakit - Izin) x 100% ("—" jika pembagi 0). '
                    .'Kantor/Remote = Senin–Jumat tetap (Alfa per tanggal). Toko & Event (Shift 6 hari/minggu, 1 libur bergilir) = Jatah Libur ceil(hari/7), Hari Kerja = hari - Jatah Libur, Alfa = maks(0, Hari Kerja - (Hadir + Cuti + Sakit + Izin)).'
                );
                $sheet->mergeCells("A{$noteRow}:M{$noteRow}");
                $sheet->getStyle("A{$noteRow}")->applyFromArray([
                    'font' => ['italic' => true, 'size' => 8.5, 'color' => ['rgb' => '4B5563']],
                    'alignment' => ['wrapText' => true],
                ]);
                $sheet->getRowDimension($noteRow)->setRowHeight(28);
            },
        ];
    }
}
