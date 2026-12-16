<?php

namespace App\Http\Controllers;

use App\Exports\BreachCheckExport;
use App\Helpers\IndonesianDateHelper;
use App\Helpers\ResponseHelper;
use App\Http\Requests\BreachCheckRequest;
use App\Http\Resources\BreachCheckResource;
use App\Http\Resources\PaginateResource;
use App\Interfaces\BreachCheckRepositoryInterface;
use App\Models\BreachCheck;
use App\Models\User;
use App\Services\MfaAuditLogger;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;
use Spatie\Permission\Middleware\PermissionMiddleware;

class BreachCheckController extends Controller implements HasMiddleware
{
    public const MAX_EXPORT_RANGE_DAYS = 90;

    private BreachCheckRepositoryInterface $breachCheckRepository;

    private MfaAuditLogger $auditLogger;

    public function __construct(
        BreachCheckRepositoryInterface $breachCheckRepository,
        MfaAuditLogger $auditLogger
    ) {
        $this->breachCheckRepository = $breachCheckRepository;
        $this->auditLogger = $auditLogger;
    }

    public static function middleware()
    {
        return [
            new Middleware(
                PermissionMiddleware::using(['cti.email-breach.check-any|cti.email-breach.check-own']),
                only: ['check', 'getAllPaginated']
            ),
            new Middleware(
                PermissionMiddleware::using(['cti.email-breach.check-any']),
                only: ['checkAll', 'exportExcel']
            ),
        ];
    }

    /**
     * Check single email for breaches
     */
    public function check(BreachCheckRequest $request)
    {
        try {
            $user = $request->user();
            $targetEmail = strtolower(trim((string) $request->email));

            if (! $user->can('cti.email-breach.check-any')) {
                if (strcasecmp($targetEmail, trim((string) $user->email)) !== 0) {
                    return ResponseHelper::jsonResponse(
                        false,
                        'You only have permission to check data breaches for your own email account.',
                        null,
                        403
                    );
                }
            }

            $breachCheck = $this->breachCheckRepository->checkEmail($targetEmail);

            return ResponseHelper::jsonResponse(
                true,
                'Breach check completed successfully',
                new BreachCheckResource($breachCheck),
                200
            );
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    /**
     * Trigger queue job to check all users for breaches
     */
    public function checkAll()
    {
        try {
            $queuedCount = $this->breachCheckRepository->checkAll();

            return ResponseHelper::jsonResponse(
                true,
                'Breach check queued for all users',
                ['queued' => $queuedCount],
                202
            );
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    /**
     * Get all breach checks with pagination
     */
    public function getAllPaginated(Request $request)
    {
        $validated = $request->validate([
            'search' => 'nullable|string',
            'row_per_page' => 'nullable|integer',
            'page' => 'nullable|integer',
        ]);

        try {
            $user = $request->user();
            $onlyEmail = $user->can('cti.email-breach.check-any') ? null : $user->email;

            $breachChecks = $this->breachCheckRepository->getAllPaginated(
                $validated['search'] ?? null,
                $validated['row_per_page'] ?? 10,
                $onlyEmail
            );

            $paginated = PaginateResource::make($breachChecks, BreachCheckResource::class)->toArray($request);
            $paginated['retention_days'] = (int) config('audit.breach_check_retention_days', 90);

            return ResponseHelper::jsonResponse(
                true,
                'Breach checks retrieved successfully',
                $paginated,
                200
            );
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    /**
     * Export email breach check history to Excel (XLSX) — Admin only.
     */
    public function exportExcel(Request $request)
    {
        $validated = $request->validate([
            'search' => 'nullable|string|max:150',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
        ]);

        $startDate = $validated['start_date'] ?? null;
        $endDate = $validated['end_date'] ?? null;

        if ($startDate && $endDate) {
            $start = Carbon::parse($startDate)->startOfDay();
            $end = Carbon::parse($endDate)->startOfDay();
            if ($start->diffInDays($end) > self::MAX_EXPORT_RANGE_DAYS) {
                $message = 'Rentang tanggal export maksimal '.self::MAX_EXPORT_RANGE_DAYS.' hari.';

                return ResponseHelper::jsonResponse(false, $message, [
                    'errors' => ['end_date' => [$message]],
                ], 422);
            }
        }

        try {
            $search = isset($validated['search']) ? trim((string) $validated['search']) : '';

            $query = BreachCheck::query()
                ->with(['user' => fn ($q) => $q->withTrashed()])
                ->when($search !== '', function ($q) use ($search) {
                    $q->where('email', 'like', "%{$search}%");
                })
                ->when($startDate, function ($q) use ($startDate) {
                    $utcStart = Carbon::parse($startDate, 'Asia/Jakarta')->startOfDay()->utc()->format('Y-m-d H:i:s');
                    $q->whereRaw('COALESCE(checked_at, created_at) >= ?', [$utcStart]);
                })
                ->when($endDate, function ($q) use ($endDate) {
                    $utcEnd = Carbon::parse($endDate, 'Asia/Jakarta')->endOfDay()->utc()->format('Y-m-d H:i:s');
                    $q->whereRaw('COALESCE(checked_at, created_at) <= ?', [$utcEnd]);
                })
                ->orderByDesc(DB::raw('COALESCE(checked_at, created_at)'));

            $records = $query->get();

            // Batch lookup user names by lowercase email for rows whose user_id is null
            $emailsWithoutUser = $records
                ->filter(fn ($r) => $r->user === null && ! empty($r->email))
                ->map(fn ($r) => strtolower(trim((string) $r->email)))
                ->unique()
                ->values()
                ->all();

            $usersByEmail = [];
            if (! empty($emailsWithoutUser)) {
                $matchedUsers = User::withTrashed()
                    ->whereIn(DB::raw('LOWER(email)'), $emailsWithoutUser)
                    ->get(['email', 'name']);

                foreach ($matchedUsers as $u) {
                    $usersByEmail[strtolower(trim((string) $u->email))] = $u->name;
                }
            }

            $rows = $records->map(function (BreachCheck $record) use ($usersByEmail): array {
                $checkedAt = $record->checked_at ?? $record->created_at;
                $emailKey = strtolower(trim((string) $record->email));
                $employeeName = $record->user?->name ?? ($usersByEmail[$emailKey] ?? '—');

                $breaches = is_array($record->breaches)
                    ? array_values(array_filter(array_map('strval', $record->breaches), fn ($v) => trim($v) !== ''))
                    : [];

                return [
                    'checked_at_wib' => $checkedAt ? IndonesianDateHelper::formatDateTimeWib($checkedAt) : '—',
                    'email' => (string) $record->email,
                    'employee_name' => $employeeName ?: '—',
                    'breach_count' => count($breaches),
                    'breach_names' => ! empty($breaches) ? implode(', ', $breaches) : '—',
                    'checked_by' => 'Admin / Sistem',
                ];
            })->all();

            /** @var User|null $actor */
            $actor = $request->user()?->load('roles');
            $actorRole = $actor?->roles?->pluck('name')->first() ?? 'User';
            $actorRoleLabel = strtolower((string) $actorRole) === 'hr'
                ? 'HR'
                : ucwords(str_replace('-', ' ', (string) $actorRole));

            $nowWib = Carbon::now('Asia/Jakarta');
            $periodLabel = match (true) {
                $startDate && $endDate => IndonesianDateHelper::formatDateRange($startDate, $endDate),
                (bool) $startDate => 'Mulai '.IndonesianDateHelper::formatDate($startDate),
                (bool) $endDate => 'Sampai '.IndonesianDateHelper::formatDate($endDate),
                default => 'Semua Tanggal',
            };

            $filterParts = [];
            if ($search !== '') {
                $filterParts[] = 'Pencarian: '.$search;
            }

            $meta = [
                'company_name' => config('company.name', 'PT Toys City'),
                'period_label' => $periodLabel,
                'filters_label' => empty($filterParts) ? 'Tidak ada filter tambahan' : implode(' | ', $filterParts),
                'actor_name' => $actor?->name ?? 'System',
                'actor_role' => $actorRoleLabel,
                'generated_at_wib' => IndonesianDateHelper::formatDateTimeWib($nowWib),
            ];

            $this->auditLogger->log('breach_check_exported', $actor, $request, [
                'format' => 'xlsx',
                'total_rows' => count($rows),
                'filters' => array_filter([
                    'search' => $search !== '' ? $search : null,
                    'start_date' => $startDate,
                    'end_date' => $endDate,
                ], fn ($v) => $v !== null && $v !== ''),
            ]);

            $filename = 'kebocoran-email_'.$nowWib->format('Ymd').'.xlsx';

            return Excel::download(
                new BreachCheckExport($rows, $meta),
                $filename
            );
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }
}
