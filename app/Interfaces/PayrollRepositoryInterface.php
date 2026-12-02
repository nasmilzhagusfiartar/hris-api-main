<?php

namespace App\Interfaces;

interface PayrollRepositoryInterface
{
    public function getAll(
        ?string $search,
        ?int $limit,
        bool $execute
    );

    public function getAllPaginated(
        ?string $search,
        int $rowPerPage
    );

    public function getById(string $id);

    public function getPayrollDetailsPaginated(
        string $payrollId,
        int $perPage = 50,
        ?string $search = null,
        ?int $departmentId = null,
        ?string $position = null
    );

    public function generatePayroll(string $salaryMonth);

    public function updatePayrollDetail(string $id, array $data);

    public function markAsPaid(string $payrollId, string $paymentDate);

    public function getStatistics();

    public function getPayrollStatistics(string $payrollId);
}
