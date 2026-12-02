<?php

namespace App\Http\Controllers;

use App\Helpers\ResponseHelper;
use App\Http\Resources\MonitoredDomainResource;
use App\Models\BrandScan;
use App\Models\MonitoredDomain;
use App\Services\MfaAuditLogger;
use App\Services\PublicDomainValidator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Middleware\PermissionMiddleware;

class MonitoredDomainController extends Controller implements HasMiddleware
{
    public const MAX_ACTIVE_DOMAINS = 20;

    public function __construct(
        private PublicDomainValidator $domainValidator,
        private MfaAuditLogger $auditLogger
    ) {}

    public static function middleware(): array
    {
        return [
            new Middleware(PermissionMiddleware::using(['cti.brand-protection.view|cti.domain.manage']), only: ['options']),
            new Middleware(PermissionMiddleware::using(['cti.domain.manage']), only: ['index', 'show', 'store', 'update', 'toggleActive', 'destroy']),
        ];
    }

    /**
     * Lightweight active domain options for Brand Protection views (dropdown, SSL/DNS monitor).
     */
    public function options(): JsonResponse
    {
        try {
            $domains = MonitoredDomain::active()
                ->orderByDesc('is_primary')
                ->orderBy('domain')
                ->get(['id', 'domain', 'label', 'is_primary']);

            return ResponseHelper::jsonResponse(
                true,
                'Monitored domain options retrieved successfully',
                $domains->map(fn (MonitoredDomain $d) => [
                    'id' => $d->id,
                    'domain' => $d->domain,
                    'label' => $d->label,
                    'is_primary' => (bool) $d->is_primary,
                ])->values(),
                200
            );
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function show(string $id): JsonResponse
    {
        try {
            $domain = MonitoredDomain::with('creator')->findOrFail($id);
            $domain->latest_scan = BrandScan::query()
                ->whereRaw('LOWER(domain) = ?', [strtolower($domain->domain)])
                ->orderByDesc('id')
                ->first();
            $domain->has_running_scan = BrandScan::query()
                ->whereRaw('LOWER(domain) = ?', [strtolower($domain->domain)])
                ->whereIn('status', ['pending', 'running'])
                ->exists();

            return ResponseHelper::jsonResponse(
                true,
                'Monitored domain retrieved successfully',
                new MonitoredDomainResource($domain),
                200
            );
        } catch (ModelNotFoundException $e) {
            return ResponseHelper::jsonResponse(false, 'Monitored domain not found', null, 404);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'active_only' => 'nullable|in:0,1,true,false',
            'search' => 'nullable|string|max:120',
        ]);

        try {
            $query = MonitoredDomain::with('creator')
                ->orderByDesc('is_primary')
                ->orderBy('domain');

            if (filter_var($validated['active_only'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                $query->where('is_active', true);
            }

            if (! empty($validated['search'])) {
                $like = '%'.trim($validated['search']).'%';
                $query->where(function ($q) use ($like) {
                    $q->where('domain', 'like', $like)
                        ->orWhere('label', 'like', $like)
                        ->orWhere('notes', 'like', $like);
                });
            }

            $domains = $query->get();

            // Attach latest scan and running scan indicator in bulk
            $domainNames = $domains->pluck('domain')->all();
            $latestScans = [];
            $runningDomains = [];

            if (! empty($domainNames)) {
                $scans = BrandScan::query()
                    ->whereIn('domain', $domainNames)
                    ->orderByDesc('id')
                    ->get();

                foreach ($scans as $scan) {
                    $key = strtolower($scan->domain);
                    if (! isset($latestScans[$key])) {
                        $latestScans[$key] = $scan;
                    }
                    if (in_array($scan->status, ['pending', 'running'], true)) {
                        $runningDomains[$key] = true;
                    }
                }
            }

            foreach ($domains as $d) {
                $key = strtolower($d->domain);
                $d->latest_scan = $latestScans[$key] ?? null;
                $d->has_running_scan = isset($runningDomains[$key]);
            }

            return ResponseHelper::jsonResponse(
                true,
                'Monitored domains retrieved successfully',
                MonitoredDomainResource::collection($domains),
                200
            );
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'domain' => 'required|string|max:255',
            'label' => 'required|string|max:150',
            'is_primary' => 'nullable|boolean',
            'is_active' => 'nullable|boolean',
            'notes' => 'nullable|string|max:1000',
        ]);

        $normalized = $this->domainValidator->validateAndNormalize($validated['domain']);
        $isActive = array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : true;

        $existingActive = MonitoredDomain::query()->where('domain', $normalized)->first();
        if ($existingActive) {
            throw ValidationException::withMessages([
                'domain' => ['Domain ini sudah terdaftar dalam daftar monitoring.'],
            ]);
        }

        if ($isActive && MonitoredDomain::active()->count() >= self::MAX_ACTIVE_DOMAINS) {
            throw ValidationException::withMessages([
                'domain' => ['Batas maksimal domain aktif tercapai (maks. '.self::MAX_ACTIVE_DOMAINS.' domain aktif). Nonaktifkan domain lain terlebih dahulu.'],
            ]);
        }

        try {
            $trashed = MonitoredDomain::onlyTrashed()->where('domain', $normalized)->first();
            $isPrimary = (bool) ($validated['is_primary'] ?? false);

            if ($isPrimary) {
                MonitoredDomain::query()->where('is_primary', true)->update(['is_primary' => false]);
            }

            if ($trashed) {
                $trashed->restore();
                $trashed->update([
                    'label' => trim($validated['label']),
                    'is_primary' => $isPrimary,
                    'is_active' => $isActive,
                    'notes' => $validated['notes'] ?? null,
                    'created_by' => Auth::id(),
                ]);
                $domain = $trashed->fresh('creator');
            } else {
                $domain = MonitoredDomain::create([
                    'domain' => $normalized,
                    'label' => trim($validated['label']),
                    'is_primary' => $isPrimary,
                    'is_active' => $isActive,
                    'notes' => $validated['notes'] ?? null,
                    'created_by' => Auth::id(),
                ])->load('creator');
            }

            $this->auditLogger->log('monitored_domain_created', Auth::user(), $request, [
                'domain_id' => $domain->id,
                'domain' => $domain->domain,
                'label' => $domain->label,
            ]);

            return ResponseHelper::jsonResponse(
                true,
                'Monitored domain created successfully',
                new MonitoredDomainResource($domain),
                201
            );
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'domain' => 'sometimes|required|string|max:255',
            'label' => 'required|string|max:150',
            'is_primary' => 'nullable|boolean',
            'is_active' => 'nullable|boolean',
            'notes' => 'nullable|string|max:1000',
        ]);

        try {
            $domain = MonitoredDomain::findOrFail($id);

            $normalized = array_key_exists('domain', $validated)
                ? $this->domainValidator->validateAndNormalize($validated['domain'])
                : $domain->domain;

            if ($normalized !== $domain->domain) {
                $duplicate = MonitoredDomain::withTrashed()
                    ->where('domain', $normalized)
                    ->where('id', '!=', $domain->id)
                    ->exists();
                if ($duplicate) {
                    throw ValidationException::withMessages([
                        'domain' => ['Domain ini sudah digunakan oleh entri lain.'],
                    ]);
                }
            }

            $newActive = array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : $domain->is_active;
            if ($newActive && ! $domain->is_active && MonitoredDomain::active()->count() >= self::MAX_ACTIVE_DOMAINS) {
                throw ValidationException::withMessages([
                    'is_active' => ['Batas maksimal domain aktif tercapai (maks. '.self::MAX_ACTIVE_DOMAINS.' domain aktif).'],
                ]);
            }

            $isPrimary = array_key_exists('is_primary', $validated) ? (bool) $validated['is_primary'] : $domain->is_primary;
            if ($isPrimary) {
                MonitoredDomain::query()->where('id', '!=', $domain->id)->where('is_primary', true)->update(['is_primary' => false]);
            }

            $domain->update([
                'domain' => $normalized,
                'label' => trim($validated['label']),
                'is_primary' => $isPrimary,
                'is_active' => $newActive,
                'notes' => array_key_exists('notes', $validated) ? $validated['notes'] : $domain->notes,
            ]);

            $this->auditLogger->log('monitored_domain_updated', Auth::user(), $request, [
                'domain_id' => $domain->id,
                'domain' => $domain->domain,
                'label' => $domain->label,
            ]);

            return ResponseHelper::jsonResponse(
                true,
                'Monitored domain updated successfully',
                new MonitoredDomainResource($domain->fresh('creator')),
                200
            );
        } catch (ModelNotFoundException $e) {
            return ResponseHelper::jsonResponse(false, 'Monitored domain not found', null, 404);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function toggleActive(Request $request, string $id): JsonResponse
    {
        try {
            $domain = MonitoredDomain::findOrFail($id);
            $nextActive = ! $domain->is_active;

            if ($nextActive && MonitoredDomain::active()->count() >= self::MAX_ACTIVE_DOMAINS) {
                throw ValidationException::withMessages([
                    'is_active' => ['Batas maksimal domain aktif tercapai (maks. '.self::MAX_ACTIVE_DOMAINS.' domain aktif).'],
                ]);
            }

            $domain->update(['is_active' => $nextActive]);

            $this->auditLogger->log(
                $nextActive ? 'monitored_domain_activated' : 'monitored_domain_deactivated',
                Auth::user(),
                $request,
                [
                    'domain_id' => $domain->id,
                    'domain' => $domain->domain,
                ]
            );

            return ResponseHelper::jsonResponse(
                true,
                $nextActive ? 'Monitored domain activated' : 'Monitored domain deactivated',
                new MonitoredDomainResource($domain->fresh('creator')),
                200
            );
        } catch (ModelNotFoundException $e) {
            return ResponseHelper::jsonResponse(false, 'Monitored domain not found', null, 404);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        try {
            $domain = MonitoredDomain::findOrFail($id);

            $hasRunningScan = BrandScan::query()
                ->whereRaw('LOWER(domain) = ?', [strtolower($domain->domain)])
                ->whereIn('status', ['pending', 'running'])
                ->exists();

            if ($hasRunningScan) {
                return ResponseHelper::jsonResponse(
                    false,
                    'Domain sedang dalam proses scan dan tidak dapat dihapus saat ini. Tunggu hingga scan selesai.',
                    null,
                    409
                );
            }

            $domain->update(['is_active' => false]);
            $domain->delete();

            $this->auditLogger->log('monitored_domain_deleted', Auth::user(), $request, [
                'domain_id' => $domain->id,
                'domain' => $domain->domain,
            ]);

            return ResponseHelper::jsonResponse(
                true,
                'Monitored domain removed from active monitoring. Historical scan records are preserved.',
                null,
                200
            );
        } catch (ModelNotFoundException $e) {
            return ResponseHelper::jsonResponse(false, 'Monitored domain not found', null, 404);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }
}
