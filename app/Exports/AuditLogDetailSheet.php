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

class AuditLogDetailSheet extends DefaultValueBinder implements FromArray, ShouldAutoSize, WithCustomValueBinder, WithEvents, WithHeadings, WithStrictNullComparison, WithTitle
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
        return 'Rincian Audit';
    }

    public function headings(): array
    {
        return [
            'No',
            'Waktu (WIB)',
            'Pengguna',
            'Email',
            'Peran',
            'Aktivitas',
            'Modul',
            'Deskripsi',
            'IP Address',
            'Perangkat',
            'Method',
            'Endpoint',
            'Status HTTP',
            'User Agent',
        ];
    }

    public function array(): array
    {
        $data = [];
        $no = 0;

        foreach ($this->rows as $row) {
            $no++;
            $device = $row['device'] ?? [];
            $deviceSummary = trim(
                ($device['browser_label'] ?? 'Unknown').' / '.($device['os_label'] ?? 'Unknown').' ('.($device['device_type'] ?? 'Desktop').')'
            );

            $statusCode = $row['request']['status_code'] ?? null;

            $data[] = [
                $no,
                $row['accessed_at_formatted'] ?? '—',
                $row['user']['name'] ?? 'Tamu',
                $row['user']['email'] ?? '—',
                $row['user']['role'] ?? 'Tamu',
                $row['activity']['label'] ?? '—',
                $row['activity']['module'] ?? '—',
                $row['activity']['description'] ?? '—',
                $row['ip_address'] ?? '—',
                $deviceSummary,
                $row['request']['method'] ?? '—',
                $row['request']['uri'] ?? '—',
                is_numeric($statusCode) ? (int) $statusCode : '—',
                $row['user_agent'] ?? '—',
            ];
        }

        return $data;
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $dataCount = count($this->rows);

                $this->applyStandardTitleBlock(
                    $sheet,
                    'RINCIAN AUDIT LOG AKTIVITAS PENGGUNA',
                    'N',
                    $this->meta,
                    'Periode: '.($this->meta['period_label'] ?? 'Semua Tanggal'),
                    'Filter: '.($this->meta['filters_label'] ?? 'Tidak ada filter tambahan')
                );

                $firstDataRow = 9;
                $lastDataRow = $firstDataRow + $dataCount - 1;

                if ($dataCount > 0) {
                    $sheet->getStyle("A{$firstDataRow}:A{$lastDataRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                    $sheet->getStyle("M{$firstDataRow}:M{$lastDataRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                    $this->applyTableBorders($sheet, 'A8', "N{$lastDataRow}");
                } else {
                    $sheet->setCellValue('A9', 'Tidak ada data audit log untuk periode dan filter yang dipilih.');
                    $sheet->mergeCells('A9:N9');
                    $sheet->getStyle('A9')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                    $this->applyTableBorders($sheet, 'A8', 'N9');
                }
            },
        ];
    }
}
