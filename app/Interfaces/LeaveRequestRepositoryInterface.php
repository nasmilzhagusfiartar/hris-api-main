<?php

namespace App\Interfaces;

interface LeaveRequestRepositoryInterface
{
    public function getAll(
        ?string $search,
        ?int $limit,
        bool $execute,
        ?string $status = null,
        ?string $leaveType = null,
        ?int $storeId = null,
        ?int $departmentId = null,
        ?string $startDate = null,
        ?string $endDate = null
    );

    public function getAllPaginated(
        ?string $search,
        int $rowPerPage,
        ?string $status = null,
        ?string $leaveType = null,
        ?int $storeId = null,
        ?int $departmentId = null,
        ?string $startDate = null,
        ?string $endDate = null
    );

    public function getById(
        string $id
    );

    public function getMyLeaveRequests();

    public function store(
        array $data
    );

    public function approve(
        string $id,
        ?string $note = null
    );

    public function reject(
        string $id,
        string $reason
    );
}
