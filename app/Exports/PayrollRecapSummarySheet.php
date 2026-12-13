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
        return 'Ringkasan';
    }

    public function array(): array
    {
        $summary = $this->report['summary'] ?? [];
        $activePeriod = $this->report['active_period'] ?? [];
        $statusRaw = strtolower((string) ($activePeriod['status'] ?? ''));
        $statusLabel = match ($statusRaw) {
            'paid' => 'Dibayar',
            'processing' => 'Diproses',
            'pending', 'draft' => 'Draft',
            default => empty($this->report['employees']) ? 'Belum Dibuat' : ucfirst($statusRaw),
        };

        $rows = [
            ['REKAP GAJI KARYAWAN'],
            ['Perusahaan', $this->meta['company_name'] ?? 'PT Toys City'],
            ['Periode Payroll', $this->meta['period_label'] ?? ($activePeriod['label'] ?? '—')],
            ['Tanggal Gajian', $this->meta['pay_date_label'] ?? '—'],
            ['Dicetak Oleh', ($this->meta['actor_name'] ?? 'Pengguna').' ('.($this->meta['actor_role'] ?? 'User').')'],
            ['Waktu Cetak', $this->meta['generated_at_wib'] ?? \App\Helpers\IndonesianDateHelper::formatDateTimeWib()],
            [],
            ['RINGKASAN PAYROLL', 'NILAI'],
            ['Jumlah Karyawan', (int) ($summary['total_employees_paid'] ?? 0)],
            ['Total Gaji Pokok (Rp)', (float) ($summary['total_base_salary'] ?? 0)],
            ['Total Potongan (Rp)', (float) ($summary['total_deductions'] ?? 0)],
            ['Total Gaji Bersih (Rp)', (float) ($summary['total_net_salary'] ?? 0)],
            ['Status', $statusLabel],
            [],
            ['REKAP PER LOKASI', 'Jumlah Karyawan', 'Total Gaji Pokok (Rp)', 'Total Potongan (Rp)', 'Total Gaji Bersih (Rp)'],
        ];

        foreach ($this->report['by_location'] ?? [] as $loc) {
            $rows[] = [
                $loc['location'] ?? '—',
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
                $dept['department'] ?: '—',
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
            1 => ['font' => ['bold' => true, 'size' => 14, 'color' => ['rgb' => 'B91C1C']]],
            8 => [
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'B91C1C']],
            ],
            15 => [
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '374151']],
            ],
        ];
    }
}
