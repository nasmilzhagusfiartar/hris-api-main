<?php

namespace App\Exports\Concerns;

use App\Helpers\IndonesianDateHelper;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

trait AppliesStandardReportLayout
{
    public const BRAND_RED = 'B91C1C';

    public const NEUTRAL_HEADER = '374151';

    public const CURRENCY_FORMAT = '"Rp "#,##0';

    public const PERCENT_FORMAT = '0.0%';

    public const DATE_FORMAT = 'dd mmm yyyy';

    public const INTEGER_FORMAT = '#,##0';

    /**
     * Insert standardized 7-row report header block above row 1 (table header moves to row 8).
     *
     * Row 1: Company Name (left) + RAHASIA (rightmost column)
     * Row 2: Company Address
     * Row 3: Report Title (UPPERCASE)
     * Row 4: Period / Sub-info
     * Row 5: Filter summary
     * Row 6: Printed by <name> (<role>) pada <datetime> WIB — TC HRIS
     * Row 7: Blank spacer
     * Row 8: Table Header (styled, frozen below, autofiltered)
     *
     * @param  array<string, mixed>  $meta
     */
    protected function applyStandardTitleBlock(
        Worksheet $sheet,
        string $reportTitle,
        string $lastColumn,
        array $meta = [],
        ?string $row4Text = null,
        ?string $row5Text = null,
        bool $enableFreezeAndFilter = true
    ): void {
        $sheet->insertNewRowBefore(1, 7);

        $companyName = trim((string) ($meta['company_name'] ?? config('company.name', 'PT Toys City')));
        $companyAddress = trim((string) config('company.address', ''));
        $periodLine = $row4Text ?? ('Periode: '.($meta['period_label'] ?? '—'));
        $filterLine = $row5Text ?? ('Filter: '.($meta['filter_summary'] ?? 'Lokasi: Semua Lokasi'));
        $actorName = $meta['actor_name'] ?? 'Pengguna';
        $actorRole = $meta['actor_role'] ?? 'User';
        $generatedAt = $meta['generated_at_wib'] ?? IndonesianDateHelper::formatDateTimeWib();
        $printedLine = "Dicetak oleh {$actorName} ({$actorRole}) pada {$generatedAt} — TC HRIS";

        $sheet->setCellValue('A1', $companyName);
        $sheet->setCellValue("{$lastColumn}1", 'RAHASIA');
        $sheet->setCellValue('A2', $companyAddress);
        $sheet->setCellValue('A3', strtoupper($reportTitle));
        $sheet->setCellValue('A4', $periodLine);
        $sheet->setCellValue('A5', $filterLine);
        $sheet->setCellValue('A6', $printedLine);

        // Merge rows 2..6 across A..lastColumn; row 1 merges A..prevCol so lastColumn holds RAHASIA
        $lastColIndex = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($lastColumn);
        if ($lastColIndex > 2) {
            $prevCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($lastColIndex - 1);
            $sheet->mergeCells("A1:{$prevCol}1");
        }
        foreach ([2, 3, 4, 5, 6] as $r) {
            $sheet->mergeCells("A{$r}:{$lastColumn}{$r}");
        }

        // Styles for title block
        $sheet->getStyle('A1')->applyFromArray([
            'font' => ['bold' => true, 'size' => 13, 'color' => ['rgb' => '111827']],
        ]);
        $sheet->getStyle("{$lastColumn}1")->applyFromArray([
            'font' => ['bold' => true, 'size' => 9, 'color' => ['rgb' => self::BRAND_RED]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_RIGHT],
        ]);
        $sheet->getStyle('A2')->applyFromArray([
            'font' => ['size' => 9, 'color' => ['rgb' => '4B5563']],
        ]);
        $sheet->getStyle('A3')->applyFromArray([
            'font' => ['bold' => true, 'size' => 11, 'color' => ['rgb' => self::BRAND_RED]],
        ]);
        $sheet->getStyle('A4:A5')->applyFromArray([
            'font' => ['size' => 9.5, 'color' => ['rgb' => '1F2937']],
        ]);
        $sheet->getStyle('A6')->applyFromArray([
            'font' => ['italic' => true, 'size' => 8.5, 'color' => ['rgb' => '6B7280']],
        ]);

        // Bottom accent divider on row 6
        $sheet->getStyle("A6:{$lastColumn}6")->applyFromArray([
            'borders' => [
                'bottom' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => self::BRAND_RED]],
            ],
        ]);

        // Style table header row (row 8)
        $sheet->getStyle("A8:{$lastColumn}8")->applyFromArray([
            'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::BRAND_RED]],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical' => Alignment::VERTICAL_CENTER,
                'wrapText' => true,
            ],
        ]);
        $sheet->getRowDimension(8)->setRowHeight(24);

        if ($enableFreezeAndFilter) {
            $sheet->freezePane('A9');
            $sheet->setAutoFilter("A8:{$lastColumn}8");
        }
    }

    /**
     * Style table borders and optional TOTAL row.
     */
    protected function applyTableBorders(Worksheet $sheet, string $startCell, string $endCell): void
    {
        $sheet->getStyle("{$startCell}:{$endCell}")->applyFromArray([
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['rgb' => 'D1D5DB'],
                ],
            ],
        ]);
    }

    /**
     * Write a trusted system-generated Excel formula (e.g. =SUM(...)) explicitly
     * as DataType::TYPE_FORMULA without triggering EscapesSpreadsheetFormulas.
     */
    protected function writeFormula(Worksheet $sheet, string $cellRef, string $formula): void
    {
        $cell = $sheet->getCell($cellRef);
        $cell->setValueExplicit($formula, DataType::TYPE_FORMULA);
        $cell->getStyle()->setQuotePrefix(false);
    }

    /**
     * Style a TOTAL row at $row across A..$lastColumn.
     */
    protected function styleTotalRow(Worksheet $sheet, int $row, string $lastColumn): void
    {
        $sheet->getStyle("A{$row}:{$lastColumn}{$row}")->applyFromArray([
            'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => '111827']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F3F4F6']],
            'borders' => [
                'top' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => '374151']],
                'bottom' => ['borderStyle' => Border::BORDER_DOUBLE, 'color' => ['rgb' => '374151']],
            ],
        ]);
    }
}
