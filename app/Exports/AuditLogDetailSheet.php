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

class AuditLogDetailSheet extends DefaultValueBinder implements FromArray, ShouldAutoSize, WithCustomValueBinder, WithEvents, WithHeadings, WithStyles, WithTitle
{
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
        return 'Audit Details';
    }

    public function headings(): array
    {
        return [
            'No',
            'Waktu (WIB)',
            'User',
            'Email',
            'Role',
            'Aksi',
            'Module',
            'Deskripsi',
            'IP Address',
            'Device',
            'Method',
            'Endpoint',
            'HTTP Status',
            'Raw User Agent',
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

            $data[] = [
                $no,
                $row['accessed_at_formatted'] ?? '-',
                $row['user']['name'] ?? 'Guest',
                $row['user']['email'] ?? '-',
                $row['user']['role'] ?? 'Guest',
                $row['activity']['label'] ?? '-',
                $row['activity']['module'] ?? '-',
                $row['activity']['description'] ?? '-',
                $row['ip_address'] ?? '-',
                $deviceSummary,
                $row['request']['method'] ?? '-',
                $row['request']['uri'] ?? '-',
                $row['request']['status_code'] ?? '-',
                $row['user_agent'] ?? '-',
            ];
        }

        return $data;
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            1 => [
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'size' => 10],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0C51D9']],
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

                $sheet->freezePane('A2');
                $sheet->getStyle("A1:{$highestColumn}{$highestRow}")->applyFromArray([
                    'borders' => [
                        'allBorders' => [
                            'borderStyle' => Border::BORDER_THIN,
                            'color' => ['rgb' => 'E5E7EB'],
                        ],
                    ],
                ]);
            },
        ];
    }
}
