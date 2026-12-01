<?php

namespace App\Interfaces;

interface ProjectRepositoryInterface
{
    public function getAll(
        ?string $search,
        ?string $status,
        ?int $limit,
        bool $execute,
        ?int $storeId = null,
        ?string $type = null,
        ?string $startDate = null,
        ?string $endDate = null
    );

    public function getAllPaginated(
        ?string $search,
        ?string $status,
        int $rowPerPage,
        ?int $storeId = null,
        ?string $type = null,
        ?string $startDate = null,
        ?string $endDate = null
    );

    public function getById(string $id);

    public function create(array $data);

    public function update(string $id, array $data);

    public function delete(string $id);

    public function getStatistics();

    public function getUpcoming(int $days = 30);
}
