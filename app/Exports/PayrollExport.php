<?php

namespace App\Exports;

use App\Exports\Concerns\AppliesStandardReportLayout;
use App\Exports\Concerns\EscapesSpreadsheetFormulas;
use App\Helpers\IndonesianDateHelper;
use App\Models\Payroll;
use App\Models\PayrollDetail;
use Carbon\Carbon;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Style\Alignment;

class PayrollExport extends DefaultValueBinder implements FromCollection, ShouldAutoSize, WithCustomValueBinder, WithEvents, WithHeadings, WithMapping, WithStrictNullComparison, WithTitle
{
    use AppliesStandardReportLayout;
    use EscapesSpreadsheetFormulas;

    protected $payrollId;

    protected $payroll;

    protected $rowNumber = 0;

    protected int $detailCount = 0;

    /** @var array<string, mixed> */
    protected array $meta = [];

    /**
     * @param  array<string, mixed>  $meta
     */
    public function __construct($payrollId, array $meta = [])
    {
        $this->payrollId = $payrollId;
        $this->payroll = Payroll::findOrFail($payrollId);
        $this->meta = $meta;
    }

    public function collection()
    {
        $items = PayrollDetail::where('payroll_id', $this->payrollId)
            ->with([
                'employee' => fn ($q) => $q->withTrashed(),
                'employee.user' => fn ($q) => $q->withTrashed(),
                'employee.jobInformation.store',
                'employee.jobInformation.departmentModel',
                'employee.bankInformation',
            ])
            ->orderBy('final_salary', 'desc')
            ->get();

        $this->detailCount = $items->count();

        return $items;
    }

    public function headings(): array
    {
        return [
            'No',
            'Kode',
            'Nama',
            'Lokasi',
            'Jabatan',
            'Bank',
            'No. Rekening',
            'Atas Nama',
            'Hari Kerja',
            'Hadir',
            'Sakit',
            'Alfa',
            'Gaji Pokok',
            'Potongan',
            'Gaji Bersih',
            'Status',
        ];
    }

    public function map($detail): array
    {
        $this->rowNumber++;

        $accountStatus = $detail->resolveEmployeeAccountStatus();
        $baseName = $detail->employee_name_snapshot
            ?: ($detail->employee?->user?->name ?? '—');
        $displayName = match ($accountStatus) {
            'deleted' => "{$baseName} (Dihapus)",
            'inactive' => "{$baseName} (Nonaktif)",
            default => $baseName,
        };

        $deduction = $detail->deduction_amount !== null && (float) $detail->deduction_amount > 0
            ? (float) $detail->deduction_amount
            : max(0.0, (float) $detail->original_salary - (float) $detail->final_salary);

        $statusLabel = match (strtolower((string) $this->payroll->status)) {
            'paid' => 'Dibayar',
            'processing' => 'Diproses',
            default => 'Draft',
        };

        return [
            $this->rowNumber,
            $detail->employee_code_snapshot ?: ($detail->employee?->code ?? '—'),
            $displayName,
            $detail->employee_location_snapshot ?: ($detail->employee?->jobInformation?->store?->name ?? 'Head Office'),
            $detail->employee_job_title_snapshot ?: ($detail->employee?->jobInformation?->job_title ?? '—'),
            $detail->employee?->bankInformation?->bank_name ?? '—',
            $detail->employee?->bankInformation?->account_number ?? '—',
            $detail->employee?->bankInformation?->account_holder_name ?? '—',
            (int) ($detail->working_days ?? 0),
            (int) ($detail->attended_days ?? 0),
            (int) ($detail->sick_days ?? 0),
            (int) ($detail->absent_days ?? 0),
            (float) ($detail->original_salary ?? 0),
            (float) $deduction,
            (float) ($detail->final_salary ?? 0),
            $statusLabel,
        ];
    }

    public function title(): string
    {
        $month = Carbon::parse($this->payroll->salary_month)->format('Y-m');

        return "Payroll {$month}";
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();

                $periodLabel = ($this->payroll->period_start && $this->payroll->period_end)
                    ? IndonesianDateHelper::formatRange($this->payroll->period_start, $this->payroll->period_end)
                    : IndonesianDateHelper::formatMonthYear($this->payroll->salary_month);

                $payDateRaw = $this->payroll->pay_date ?? $this->payroll->payment_date;
                $payDateLabel = $payDateRaw ? IndonesianDateHelper::formatDate($payDateRaw) : '—';

                $this->applyStandardTitleBlock(
                    $sheet,
                    'RINCIAN PAYROLL KARYAWAN',
                    'P',
                    $this->meta,
                    "Periode: {$periodLabel} | Tanggal Gajian: {$payDateLabel}",
                    'Status Payroll: '.match (strtolower((string) $this->payroll->status)) {
                        'paid' => 'Dibayar',
                        'processing' => 'Diproses',
                        default => 'Draft',
                    }
                );

                $firstDataRow = 9;
                $lastDataRow = $firstDataRow + $this->detailCount - 1;

                if ($this->detailCount > 0) {
                    $sheet->getStyle("A{$firstDataRow}:A{$lastDataRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                    $sheet->getStyle("I{$firstDataRow}:L{$lastDataRow}")->getNumberFormat()->setFormatCode(self::INTEGER_FORMAT);
                    $sheet->getStyle("I{$firstDataRow}:L{$lastDataRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                    $sheet->getStyle("M{$firstDataRow}:O{$lastDataRow}")->getNumberFormat()->setFormatCode(self::CURRENCY_FORMAT);
                    $sheet->getStyle("M{$firstDataRow}:O{$lastDataRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
                    $sheet->getStyle("P{$firstDataRow}:P{$lastDataRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

                    $totalRow = $lastDataRow + 1;
                    $sheet->setCellValue("A{$totalRow}", 'TOTAL');
                    $sheet->mergeCells("A{$totalRow}:H{$totalRow}");
                    $sheet->getStyle("A{$totalRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);

                    foreach (['I', 'J', 'K', 'L'] as $col) {
                        $this->writeFormula($sheet, "{$col}{$totalRow}", "=SUM({$col}{$firstDataRow}:{$col}{$lastDataRow})");
                        $sheet->getStyle("{$col}{$totalRow}")->getNumberFormat()->setFormatCode(self::INTEGER_FORMAT);
                        $sheet->getStyle("{$col}{$totalRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                    }
                    foreach (['M', 'N', 'O'] as $col) {
                        $this->writeFormula($sheet, "{$col}{$totalRow}", "=SUM({$col}{$firstDataRow}:{$col}{$lastDataRow})");
                        $sheet->getStyle("{$col}{$totalRow}")->getNumberFormat()->setFormatCode(self::CURRENCY_FORMAT);
                        $sheet->getStyle("{$col}{$totalRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
                    }
                    $sheet->setCellValue("P{$totalRow}", '');

                    $this->applyTableBorders($sheet, 'A8', "P{$totalRow}");
                    $this->styleTotalRow($sheet, $totalRow, 'P');
                } else {
                    $sheet->setCellValue('A9', 'Belum ada data payroll untuk periode ini.');
                    $sheet->mergeCells('A9:P9');
                    $sheet->getStyle('A9')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                    $this->applyTableBorders($sheet, 'A8', 'P9');
                }
            },
        ];
    }
}
