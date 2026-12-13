<?php

namespace App\Exports;

use App\Exports\Concerns\EscapesSpreadsheetFormulas;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class PayrollRecapDetailSheet extends DefaultValueBinder implements FromArray, ShouldAutoSize, WithCustomValueBinder, WithEvents, WithHeadings, WithStyles, WithTitle
{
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
        return 'Rincian Karyawan';
    }

    public function headings(): array
    {
        return [
            'No',
            'Kode Karyawan',
            'Nama',
            'Lokasi',
            'Department',
            'Jabatan',
            'Gaji Pokok (Rp)',
            'Hari Kerja',
            'Hadir',
            'Alfa',
            'Potongan (Rp)',
            'Gaji Bersih (Rp)',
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
                $emp['code'] ?? '—',
                $empName,
                $emp['location'] ?? '—',
                $emp['department'] ?: '—',
                $emp['job_title'] ?? '—',
                (float) ($emp['base_salary'] ?? 0),
                (int) ($emp['working_days'] ?? 0),
                (int) ($emp['attended_days'] ?? 0),
                (int) ($emp['absent_days'] ?? 0),
                (float) ($emp['deductions'] ?? 0),
                (float) ($emp['net_salary'] ?? 0),
                $empStLabel,
            ];
        }

        return $rows;
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            1 => [
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'size' => 11],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'B91C1C']],
                'alignment' => [
                    'horizontal' => Alignment::HORIZONTAL_CENTER,
                    'vertical' => Alignment::VERTICAL_CENTER,
                ],
            ],
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $highestRow = $sheet->getHighestRow();
                $highestColumn = $sheet->getHighestColumn();

                $sheet->getStyle("A1:{$highestColumn}{$highestRow}")->applyFromArray([
                    'borders' => [
                        'allBorders' => [
                            'borderStyle' => Border::BORDER_THIN,
                            'color' => ['rgb' => 'D1D5DB'],
                        ],
                    ],
                ]);

                if ($highestRow >= 2) {
                    $sheet->getStyle("G2:G{$highestRow}")->getNumberFormat()->setFormatCode('#,##0');
                    $sheet->getStyle("K2:L{$highestRow}")->getNumberFormat()->setFormatCode('#,##0');
                    $sheet->getStyle("G2:G{$highestRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
                    $sheet->getStyle("K2:L{$highestRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
                    $sheet->getStyle("H2:J{$highestRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                }

                $sheet->getRowDimension(1)->setRowHeight(24);
            },
        ];
    }
}
