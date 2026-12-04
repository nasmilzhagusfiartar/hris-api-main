<?php

namespace App\Exports;

use App\Exports\Concerns\EscapesSpreadsheetFormulas;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class PayrollRecapSummarySheet extends DefaultValueBinder implements FromArray, ShouldAutoSize, WithCustomValueBinder, WithStyles, WithTitle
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
        return 'Summary';
    }

    public function array(): array
    {
        $summary = $this->report['summary'] ?? [];
        $activePeriod = $this->report['active_period'] ?? [];

        $rows = [
            ['REKAP GAJI KARYAWAN (CONFIDENTIAL)'],
            ['Perusahaan', $this->meta['company_name'] ?? 'PT Hero Intiputra'],
            ['Periode Payroll', $activePeriod['label'] ?? '-'],
            ['Dibuat Oleh', ($this->meta['actor_name'] ?? 'User').' ('.($this->meta['actor_role'] ?? 'User').')'],
            ['Waktu Generate', $this->meta['generated_at_wib'] ?? now('Asia/Jakarta')->format('d M Y, H:i').' WIB'],
            [],
            ['RINGKASAN PAYROLL', 'NILAI'],
            ['Total Karyawan Dibayar', (int) ($summary['total_employees_paid'] ?? 0)],
            ['Total Gaji Pokok (Rp)', (float) ($summary['total_base_salary'] ?? 0)],
            ['Total Potongan (Rp)', (float) ($summary['total_deductions'] ?? 0)],
            ['Total Gaji Bersih (Rp)', (float) ($summary['total_net_salary'] ?? 0)],
            ['Rata-rata Gaji Bersih (Rp)', (float) ($summary['average_net_salary'] ?? 0)],
            [],
            ['REKAP PER LOKASI', 'Jumlah Karyawan', 'Total Gaji Pokok (Rp)', 'Total Potongan (Rp)', 'Total Gaji Bersih (Rp)'],
        ];

        foreach ($this->report['by_location'] ?? [] as $loc) {
            $rows[] = [
                $loc['location'] ?? '-',
                (int) ($loc['employees_count'] ?? 0),
                (float) ($loc['total_base_salary'] ?? 0),
                (float) ($loc['total_deductions'] ?? 0),
                (float) ($loc['total_net_salary'] ?? 0),
            ];
        }

        $rows[] = [];
        $rows[] = ['REKAP PER DEPARTMENT', 'Jumlah Karyawan', 'Total Gaji Pokok (Rp)', 'Total Potongan (Rp)', 'Total Gaji Bersih (Rp)'];

        foreach ($this->report['by_department'] ?? [] as $dept) {
            $rows[] = [
                $dept['department'] ?? '-',
                (int) ($dept['employees_count'] ?? 0),
                (float) ($dept['total_base_salary'] ?? 0),
                (float) ($dept['total_deductions'] ?? 0),
                (float) ($dept['total_net_salary'] ?? 0),
            ];
        }

        return $rows;
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            1 => ['font' => ['bold' => true, 'size' => 14, 'color' => ['rgb' => '0C51D9']]],
            7 => [
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0C51D9']],
            ],
            14 => [
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0C51D9']],
            ],
        ];
    }
}
