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

class BreachCheckExport extends DefaultValueBinder implements FromArray, ShouldAutoSize, WithCustomValueBinder, WithEvents, WithHeadings, WithStrictNullComparison, WithTitle
{
    use AppliesStandardReportLayout;
    use EscapesSpreadsheetFormulas;

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        private array $rows,
        private array $meta = []
    ) {}

    public function title(): string
    {
        return 'Kebocoran Email';
    }

    public function headings(): array
    {
        return [
            'No',
            'Tanggal Cek',
            'Email',
            'Nama Karyawan',
            'Jumlah Breach',
            'Nama Breach',
            'Diperiksa Oleh',
        ];
    }

    public function array(): array
    {
        $data = [];
        $no = 0;

        foreach ($this->rows as $row) {
            $no++;
            $breachCount = is_numeric($row['breach_count'] ?? null)
                ? (int) $row['breach_count']
                : 0;

            $data[] = [
                $no,
                $row['checked_at_wib'] ?? '—',
                self::maskEmail((string) ($row['email'] ?? '')),
                $row['employee_name'] ?? '—',
                $breachCount,
                $row['breach_names'] ?? '—',
                $row['checked_by'] ?? 'Admin / Sistem',
            ];
        }

        return $data;
    }

    public static function maskEmail(string $email): string
    {
        $trimmed = trim($email);
        if ($trimmed === '' || ! str_contains($trimmed, '@')) {
            return $trimmed !== '' ? $trimmed : '—';
        }

        [$local, $domain] = explode('@', $trimmed, 2);
        $len = mb_strlen($local);
        if ($len <= 1) {
            $visible = $local;
        } elseif ($len === 2) {
            $visible = mb_substr($local, 0, 1);
        } else {
            $visible = mb_substr($local, 0, 2);
        }

        return $visible.'***@'.$domain;
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $dataCount = count($this->rows);

                $this->applyStandardTitleBlock(
                    $sheet,
                    'RIWAYAT PENGECEKAN KEBOCORAN EMAIL',
                    'G',
                    $this->meta,
                    'Periode: '.($this->meta['period_label'] ?? 'Semua Tanggal'),
                    'Filter: '.($this->meta['filters_label'] ?? 'Tidak ada filter tambahan')
                );

                $firstDataRow = 9;
                $lastDataRow = $firstDataRow + $dataCount - 1;

                if ($dataCount > 0) {
                    $sheet->getStyle("A{$firstDataRow}:A{$lastDataRow}")
                        ->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                    $sheet->getStyle("E{$firstDataRow}:E{$lastDataRow}")
                        ->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
                    $sheet->getStyle("E{$firstDataRow}:E{$lastDataRow}")
                        ->getNumberFormat()->setFormatCode(self::INTEGER_FORMAT);
                    $this->applyTableBorders($sheet, 'A8', "G{$lastDataRow}");
                } else {
                    $sheet->setCellValue('A9', 'Tidak ada data riwayat pengecekan kebocoran email untuk filter yang dipilih.');
                    $sheet->mergeCells('A9:G9');
                    $sheet->getStyle('A9')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                    $this->applyTableBorders($sheet, 'A8', 'G9');
                }
            },
        ];
    }
}
