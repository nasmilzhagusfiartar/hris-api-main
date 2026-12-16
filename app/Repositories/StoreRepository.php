<?php

namespace App\Repositories;

use App\Interfaces\StoreRepositoryInterface;
use App\Models\Store;
use App\Models\Team;
use App\Models\TeamMember;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

class StoreRepository implements StoreRepositoryInterface
{
    public function getAll(
        ?string $search,
        ?string $brand,
        ?string $city,
        ?bool $isActive,
        ?int $limit,
        bool $execute
    ): Builder|Collection {
        $authUser = auth()->user();
        $scopedStoreIds = $authUser ? $authUser->scopedStoreIds() : null;
        $teamsEnabled = (bool) config('features.teams', false);

        $relations = ['head'];
        $counts = ['activeJobInformations'];
        if ($teamsEnabled) {
            $relations['teams'] = fn ($q) => $q->withCount('members')->orderBy('name');
            $counts[] = 'teams';
        }

        $query = Store::query()
            ->when($scopedStoreIds !== null, fn (Builder $q) => $q->whereIn('id', $scopedStoreIds))
            ->with($relations)
            ->withCount($counts)
            ->when($search, function (Builder $q) use ($search) {
                $q->where(function (Builder $sub) use ($search) {
                    $sub->where('name', 'like', '%'.$search.'%')
                        ->orWhere('code', 'like', '%'.$search.'%')
                        ->orWhere('city', 'like', '%'.$search.'%')
                        ->orWhere('address', 'like', '%'.$search.'%');
                });
            })
            ->when($brand, fn (Builder $q) => $q->where('brand', $brand))
            ->when($city, fn (Builder $q) => $q->where('city', 'like', '%'.$city.'%'))
            ->when($isActive !== null, fn (Builder $q) => $q->where('is_active', $isActive))
            ->orderByRaw("CASE WHEN type = 'head_office' THEN 0 ELSE 1 END")
            ->orderBy('name');

        if ($limit) {
            $query->take($limit);
        }

        return $execute ? $query->get() : $query;
    }

    public function getAllPaginated(
        ?string $search,
        ?string $brand,
        ?string $city,
        ?bool $isActive,
        int $rowPerPage
    ): LengthAwarePaginator {
        return $this->getAll($search, $brand, $city, $isActive, null, false)
            ->paginate($rowPerPage);
    }

    public function getById(string|int $id): Store
    {
        $teamsEnabled = (bool) config('features.teams', false);
        $relations = ['head'];
        $counts = ['activeJobInformations'];
        if ($teamsEnabled) {
            $relations['teams'] = fn ($q) => $q->with('leader')->withCount('members')->orderBy('name');
            $counts[] = 'teams';
        }

        $store = Store::with($relations)
            ->withCount($counts)
            ->findOrFail($id);

        $authUser = auth()->user();
        $scopedStoreIds = $authUser ? $authUser->scopedStoreIds() : null;
        if ($scopedStoreIds !== null && ! in_array((int) $store->id, $scopedStoreIds, true)) {
            throw new HttpException(403, 'You do not have permission to access other stores.');
        }

        // Reuse the single activeJobInformations() definition so Active = Internal + Vendor = sum(By Job Title)
        $activeJobs = $store->activeJobInformations()
            ->get(['job_title', 'employment_type']);

        $internalCount = 0;
        $vendorCount = 0;
        $titleCounts = [];

        foreach ($activeJobs as $job) {
            $empType = $job->employment_type instanceof \BackedEnum
                ? strtolower($job->employment_type->value)
                : strtolower((string) $job->employment_type);
            if ($empType === 'vendor') {
                $vendorCount++;
            } else {
                $internalCount++;
            }

            $title = trim((string) ($job->job_title ?: 'Unassigned'));
            $titleCounts[$title] = ($titleCounts[$title] ?? 0) + 1;
        }

        arsort($titleCounts);
        $breakdown = [];
        foreach ($titleCounts as $title => $count) {
            $breakdown[] = ['job_title' => $title, 'count' => $count];
        }

        $store->setAttribute('internal_employees_count', $internalCount);
        $store->setAttribute('vendor_employees_count', $vendorCount);
        $store->setAttribute('job_title_breakdown', $breakdown);

        return $store;
    }

    private function generateUniqueCode(string $type): string
    {
        $existingCodes = Store::withTrashed()
            ->whereNotNull('code')
            ->pluck('code')
            ->map(fn ($c) => trim((string) $c))
            ->all();

        if ($type === Store::TYPE_HEAD_OFFICE) {
            $max = 0;
            foreach ($existingCodes as $c) {
                if (preg_match('/^HO-(\d+)$/i', $c, $m)) {
                    $max = max($max, (int) $m[1]);
                }
            }
            $next = $max + 1;
            $candidate = sprintf('HO-%02d', $next);
            while (Store::withTrashed()->where('code', $candidate)->exists()) {
                $next++;
                $candidate = sprintf('HO-%02d', $next);
            }

            return $candidate;
        }

        $max = 0;
        foreach ($existingCodes as $c) {
            if (preg_match('/^\d+$/', $c)) {
                $max = max($max, (int) $c);
            }
        }
        $next = $max + 1;
        $candidate = sprintf('%02d', $next);
        while (Store::withTrashed()->where('code', $candidate)->exists()) {
            $next++;
            $candidate = sprintf('%02d', $next);
        }

        return $candidate;
    }

    public function create(array $data): Store
    {
        return DB::transaction(function () use ($data) {
            $type = $data['type'] ?? Store::TYPE_STORE;
            $code = isset($data['code']) && trim((string) $data['code']) !== ''
                ? trim((string) $data['code'])
                : $this->generateUniqueCode($type);

            $store = Store::create([
                'code' => $code,
                'type' => $type,
                'name' => $data['name'],
                'brand' => ! empty($data['brand']) ? $data['brand'] : ($type === Store::TYPE_HEAD_OFFICE ? 'PT Toys City' : 'Toys City'),
                'city' => $data['city'],
                'address' => $data['address'] ?? null,
                'phone' => $data['phone'] ?? null,
                'is_active' => $data['is_active'] ?? true,
                'head_user_id' => $data['head_user_id'] ?? null,
            ]);

            // Auto-create default store teams only when Teams module is enabled
            if ($type === Store::TYPE_STORE && config('features.teams', false)) {
                foreach (Store::DEFAULT_STORE_TEAMS as $teamDef) {
                    Team::create([
                        'store_id' => $store->id,
                        'name' => $teamDef['name'],
                        'description' => $teamDef['description'],
                        'status' => 'active',
                        'expected_size' => 10,
                        'department' => null,
                        'responsibilities' => [],
                    ]);
                }
            }

            $teamsEnabled = (bool) config('features.teams', false);
            $relations = ['head'];
            $counts = ['activeJobInformations'];
            if ($teamsEnabled) {
                $relations['teams'] = fn ($q) => $q->withCount('members')->orderBy('name');
                $counts[] = 'teams';
            }

            return $store->load($relations)->loadCount($counts);
        });
    }

    public function update(string|int $id, array $data): Store
    {
        return DB::transaction(function () use ($id, $data) {
            $store = Store::findOrFail($id);
            if (! array_key_exists('code', $data) || $data['code'] === null || trim((string) $data['code']) === '') {
                unset($data['code']);
            }
            $store->update($data);

            $teamsEnabled = (bool) config('features.teams', false);
            $relations = ['head'];
            $counts = ['activeJobInformations'];
            if ($teamsEnabled) {
                $relations['teams'] = fn ($q) => $q->withCount('members')->orderBy('name');
                $counts[] = 'teams';
            }

            return $store->fresh($relations)->loadCount($counts);
        });
    }

    public function delete(string|int $id): bool
    {
        return DB::transaction(function () use ($id) {
            $store = Store::findOrFail($id);

            $hasActiveEmployees = $store->activeJobInformations()->exists();
            if ($hasActiveEmployees) {
                throw new HttpException(422, 'Cannot delete store that still has active employees assigned.');
            }

            $now = now();
            $teamIds = $store->teams()->pluck('id')->all();
            $endedMemberships = 0;

            if (! empty($teamIds)) {
                $endedMemberships = TeamMember::whereIn('team_id', $teamIds)
                    ->whereNull('left_at')
                    ->update(['left_at' => $now]);

                Team::whereIn('id', $teamIds)->update(['deleted_at' => $now]);
            }

            $deleted = (bool) $store->delete();

            if ($deleted && Schema::hasTable('audit_logs')) {
                try {
                    $actor = auth()->user();
                    $req = request();
                    $uri = $req ? ('/'.$req->path()) : "/api/v1/stores/{$store->id}";
                    DB::table('audit_logs')->insert([
                        'uuid' => (string) Str::uuid(),
                        'type' => 'request',
                        'event' => 'store_deleted',
                        'user_id' => $actor?->id,
                        'method' => 'DELETE',
                        'uri' => Str::limit($uri, 500, ''),
                        'response_status' => 200,
                        'content' => json_encode([
                            'ip_address' => $req?->ip() ?: '127.0.0.1',
                            'uri' => $uri,
                            'method' => 'DELETE',
                            'controller_action' => 'Store::delete_cascade',
                            'headers' => ['user-agent' => (string) ($req?->userAgent() ?: 'System')],
                            'payload' => [
                                'store_id' => $store->id,
                                'store_name' => $store->name,
                                'deleted_team_ids' => $teamIds,
                                'ended_memberships' => $endedMemberships,
                            ],
                            'response_status' => 200,
                            'user' => $actor ? [
                                'id' => $actor->id,
                                'name' => $actor->name,
                                'email' => $actor->email,
                            ] : null,
                            'mfa_event' => 'store_deleted',
                            'mfa_meta' => [
                                'store_id' => $store->id,
                                'store_name' => $store->name,
                                'deleted_team_ids' => $teamIds,
                                'ended_memberships' => $endedMemberships,
                            ],
                        ]),
                        'created_at' => $now->copy()->setTimezone('UTC')->format('Y-m-d H:i:s'),
                    ]);
                } catch (\Throwable) {
                    // Never fail store deletion if audit log insert fails
                }
            }

            return $deleted;
        });
    }
}
