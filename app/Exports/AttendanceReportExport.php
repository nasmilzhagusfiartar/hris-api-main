<?php

namespace App\Exports;

use App\Exports\Concerns\EscapesSpreadsheetFormulas;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class AttendanceReportExport extends DefaultValueBinder implements FromArray, ShouldAutoSize, WithCustomValueBinder, WithHeadings, WithStyles
{
    use EscapesSpreadsheetFormulas;

    /**
     * @param  array<int, array<string, mixed>>  $employeesSummary
     */
    public function __construct(
        private array $employeesSummary
    ) {}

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
            $rateLabel = $rate !== null ? number_format((float) $rate, 1).'%' : '—';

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
                $rateLabel,
            ];
        }

        return $rows;
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            1 => ['font' => ['bold' => true]],
        ];
    }
}
