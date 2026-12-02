<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MonitoredDomainResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $latestScan = $this->latest_scan ?? null;

        return [
            'id' => $this->id,
            'domain' => $this->domain,
            'label' => $this->label,
            'is_primary' => (bool) $this->is_primary,
            'is_active' => (bool) $this->is_active,
            'notes' => $this->notes,
            'created_by' => $this->created_by,
            'creator_name' => $this->whenLoaded('creator', fn () => $this->creator?->name),
            'has_running_scan' => (bool) ($this->has_running_scan ?? false),
            'latest_scan' => $latestScan ? [
                'id' => $latestScan->id,
                'status' => $latestScan->status,
                'total_found' => $latestScan->total_found,
                'created_at' => $latestScan->created_at?->toIso8601String(),
                'completed_at' => $latestScan->completed_at?->toIso8601String(),
            ] : null,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
