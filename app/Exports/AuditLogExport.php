<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\WithMultipleSheets;

class AuditLogExport implements WithMultipleSheets
{
    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, mixed>  $summary
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        private array $rows,
        private array $summary,
        private array $meta = []
    ) {}

    public function sheets(): array
    {
        return [
            new AuditLogSummarySheet($this->summary, $this->meta),
            new AuditLogDetailSheet($this->rows, $this->meta),
        ];
    }
}
