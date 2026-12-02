<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\WithMultipleSheets;

class PayrollRecapExport implements WithMultipleSheets
{
    /**
     * @param  array<string, mixed>  $report
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        private array $report,
        private array $meta = []
    ) {}

    public function sheets(): array
    {
        return [
            new PayrollRecapSummarySheet($this->report, $this->meta),
            new PayrollRecapDetailSheet($this->report, $this->meta),
        ];
    }
}
