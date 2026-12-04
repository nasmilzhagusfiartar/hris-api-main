<?php

namespace App\DTOs;

use App\Models\Project;

class ProjectDto
{
    public function __construct(
        public readonly ?int $store_id,
        public readonly string $name,
        public readonly string $type,
        public readonly ?string $venue,
        public readonly ?string $priority,
        public readonly string $status,
        public readonly string $start_date,
        public readonly ?string $end_date = null,
        public readonly ?string $description = null,
        public readonly ?string $photo = null,
        public readonly ?float $budget = null,
        public readonly ?int $project_leader_id = null,
    ) {}

    public function toArray(): array
    {
        return [
            'store_id' => $this->store_id,
            'name' => $this->name,
            'type' => $this->type,
            'venue' => $this->venue,
            'priority' => $this->priority,
            'status' => $this->status,
            'start_date' => $this->start_date,
            'end_date' => $this->end_date,
            'description' => $this->description,
            'photo' => $this->photo,
            'budget' => $this->budget,
            'project_leader_id' => $this->project_leader_id,
        ];
    }

    public static function fromArray(array $data): self
    {
        return new self(
            store_id: isset($data['store_id']) && $data['store_id'] !== '' ? (int) $data['store_id'] : null,
            name: $data['name'],
            type: $data['type'],
            venue: isset($data['venue']) && trim((string) $data['venue']) !== '' ? trim((string) $data['venue']) : null,
            priority: array_key_exists('priority', $data) && $data['priority'] !== '' ? $data['priority'] : null,
            status: $data['status'] ?? 'planned',
            start_date: $data['start_date'],
            end_date: ! empty($data['end_date']) ? $data['end_date'] : null,
            description: $data['description'] ?? null,
            photo: $data['photo'] ?? null,
            budget: isset($data['budget']) && $data['budget'] !== '' ? (float) $data['budget'] : null,
            project_leader_id: isset($data['project_leader_id']) && $data['project_leader_id'] !== '' ? (int) $data['project_leader_id'] : null,
        );
    }

    public static function fromArrayForUpdate(array $data, Project $existingProject): self
    {
        return new self(
            store_id: array_key_exists('store_id', $data) && $data['store_id'] !== '' ? (int) $data['store_id'] : $existingProject->store_id,
            name: $data['name'] ?? $existingProject->name,
            type: $data['type'] ?? $existingProject->type,
            venue: array_key_exists('venue', $data) ? (trim((string) $data['venue']) !== '' ? trim((string) $data['venue']) : null) : $existingProject->venue,
            priority: $data['priority'] ?? $existingProject->priority,
            status: $data['status'] ?? $existingProject->status,
            start_date: $data['start_date'] ?? ($existingProject->start_date ? $existingProject->start_date->format('Y-m-d') : now()->format('Y-m-d')),
            end_date: array_key_exists('end_date', $data) ? (! empty($data['end_date']) ? $data['end_date'] : null) : ($existingProject->end_date ? $existingProject->end_date->format('Y-m-d') : null),
            description: array_key_exists('description', $data) ? $data['description'] : $existingProject->description,
            photo: $data['photo'] ?? $existingProject->photo,
            budget: array_key_exists('budget', $data) ? ($data['budget'] !== '' && $data['budget'] !== null ? (float) $data['budget'] : null) : ($existingProject->budget !== null ? (float) $existingProject->budget : null),
            project_leader_id: array_key_exists('project_leader_id', $data) ? ($data['project_leader_id'] !== '' && $data['project_leader_id'] !== null ? (int) $data['project_leader_id'] : null) : $existingProject->project_leader_id,
        );
    }
}
