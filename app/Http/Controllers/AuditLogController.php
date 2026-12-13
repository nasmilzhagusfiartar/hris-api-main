<?php

namespace App\Http\Controllers;

use App\Exports\AuditLogExport;
use App\Helpers\ResponseHelper;
use App\Helpers\UserAgentParser;
use App\Http\Resources\AuditLogResource;
use App\Http\Resources\PaginateResource;
use App\Models\User;
use App\Services\MfaAuditLogger;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;
use Spatie\Permission\Middleware\PermissionMiddleware;

class AuditLogController extends Controller implements HasMiddleware
{
    public const MAX_EXPORT_ROWS = 5000;

    public const DEFAULT_RANGE_DAYS = 7;

    public const MAX_RANGE_DAYS = 90;

    private const ALLOWED_ACTIVITIES = 'all,auth,export,login,logout,failed_login,create,update,delete,access,mfa_enabled,mfa_disabled,mfa_success,mfa_failed,mfa_recovery_used,mfa_locked,mfa_reset,account_deactivated,account_reactivated,team_member_removed,team_lead_unassigned,employee_exported,sensitive_data_viewed,project_member_removed,payroll_report_exported,report_exported,department_created,department_updated,department_activated,department_deactivated,department_deleted,audit_log_exported,monitored_domain_created,monitored_domain_updated,monitored_domain_activated,monitored_domain_deactivated,monitored_domain_deleted,store_deleted';

    private const SENSITIVE_EVENT_TYPES = [
        'sensitive_data_viewed',
        'employee_exported',
        'payroll_report_exported',
        'audit_log_exported',
        'account_deactivated',
        'account_reactivated',
        'mfa_disabled',
        'mfa_reset',
        'mfa_locked',
    ];

    public function __construct(
        private MfaAuditLogger $auditLogger
    ) {}

    public static function middleware(): array
    {
        return [
            new Middleware(PermissionMiddleware::using(['audit-log.view']), only: ['index', 'export']),
        ];
    }

    /**
     * Get paginated audit user & session activity logs (read-only).
     */
    public function index(Request $request)
    {
        $validated = $request->validate([
            'search' => 'nullable|string|max:150',
            'activity_type' => 'nullable|string|in:'.self::ALLOWED_ACTIVITIES,
            'action' => 'nullable|string|in:'.self::ALLOWED_ACTIVITIES,
            'user_id' => 'nullable|integer|min:1',
            'user' => 'nullable|string|max:150',
            'module' => 'nullable|string|max:100',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'row_per_page' => 'nullable|integer|min:5|max:100',
            'page' => 'nullable|integer|min:1',
        ]);

        if ($rangeError = $this->validateDateRange($validated)) {
            return ResponseHelper::jsonResponse(false, $rangeError, [
                'errors' => ['end_date' => [$rangeError]],
            ], 422);
        }

        try {
            $perPage = (int) ($validated['row_per_page'] ?? 15);
            $query = $this->buildFilteredQuery($validated);

            $paginator = $query
                ->orderByDesc('sequence')
                ->paginate($perPage);

            $items = collect($paginator->items());
            $this->enrichItems($items);

            $paginatedData = PaginateResource::make($paginator, AuditLogResource::class)->toArray($request);

            // Attach current active session info (parsed on-the-fly)
            $currentUser = Auth::user()?->load('roles');
            $rawCurrentUa = (string) $request->userAgent();
            $flatHeaders = [];
            foreach ($request->headers->all() as $k => $v) {
                $flatHeaders[strtolower($k)] = is_array($v) ? ($v[0] ?? '') : $v;
            }

            $paginatedData['current_session'] = [
                'ip_address' => $request->ip() ?: '127.0.0.1',
                'user_agent' => $rawCurrentUa,
                'device' => UserAgentParser::parse($rawCurrentUa, $flatHeaders),
                'accessed_at_formatted' => Carbon::now('Asia/Jakarta')->format('d M Y, H:i').' WIB',
                'user' => $currentUser ? [
                    'id' => $currentUser->id,
                    'name' => $currentUser->name,
                    'email' => $currentUser->email,
                    'roles' => $currentUser->roles->pluck('name')->values()->all(),
                ] : null,
            ];

            return ResponseHelper::jsonResponse(
                true,
                'Audit logs retrieved successfully',
                $paginatedData,
                200
            );
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    /**
     * Export filtered audit logs to PDF or Excel (XLSX).
     */
    public function export(Request $request)
    {
        $validated = $request->validate([
            'format' => 'nullable|string|in:pdf,xlsx',
            'search' => 'nullable|string|max:150',
            'activity_type' => 'nullable|string|in:'.self::ALLOWED_ACTIVITIES,
            'action' => 'nullable|string|in:'.self::ALLOWED_ACTIVITIES,
            'user_id' => 'nullable|integer|min:1',
            'user' => 'nullable|string|max:150',
            'module' => 'nullable|string|max:100',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
        ]);

        if ($rangeError = $this->validateDateRange($validated)) {
            return ResponseHelper::jsonResponse(false, $rangeError, [
                'errors' => ['end_date' => [$rangeError]],
            ], 422);
        }

        try {
            $format = $validated['format'] ?? 'pdf';
            $moduleFilter = isset($validated['module']) ? trim((string) $validated['module']) : '';

            $query = $this->buildFilteredQuery($validated);
            $totalCount = (clone $query)->count();

            if ($totalCount > self::MAX_EXPORT_ROWS) {
                return ResponseHelper::jsonResponse(
                    false,
                    'Jumlah data melebihi batas maksimal export ('.number_format(self::MAX_EXPORT_ROWS).' baris). Ditemukan '.number_format($totalCount).' baris. Silakan persempit rentang tanggal atau filter terlebih dahulu.',
                    [
                        'total_rows' => $totalCount,
                        'max_rows' => self::MAX_EXPORT_ROWS,
                    ],
                    422
                );
            }

            $items = $query
                ->orderByDesc('sequence')
                ->limit(self::MAX_EXPORT_ROWS)
                ->get();

            $this->enrichItems($items);

            $rows = $items
                ->map(fn ($item) => (new AuditLogResource($item))->toArray($request))
                ->values();

            if ($moduleFilter !== '') {
                $needle = strtolower($moduleFilter);
                $rows = $rows->filter(function (array $row) use ($needle) {
                    return str_contains(strtolower((string) ($row['activity']['module'] ?? '')), $needle);
                })->values();
            }

            $rowsArray = $rows->all();
            $summary = $this->buildExportSummary($rowsArray);

            /** @var User|null $actor */
            $actor = Auth::user()?->load('roles');
            $actorRole = $actor?->roles?->pluck('name')->first() ?? 'User';
            $actorRoleLabel = strtolower((string) $actorRole) === 'hr'
                ? 'HR'
                : ucwords(str_replace('-', ' ', (string) $actorRole));

            $generatedAtWib = Carbon::now('Asia/Jakarta')->format('d M Y, H:i').' WIB';

            $startDate = $validated['start_date'] ?? null;
            $endDate = $validated['end_date'] ?? null;
            $periodLabel = match (true) {
                $startDate && $endDate => "{$startDate} s/d {$endDate}",
                (bool) $startDate => "Mulai {$startDate}",
                (bool) $endDate => "Sampai {$endDate}",
                default => 'Semua Tanggal',
            };

            $filterParts = [];
            $activityType = $validated['activity_type'] ?? ($validated['action'] ?? null);
            if ($activityType && $activityType !== 'all') {
                $filterParts[] = 'Action: '.$activityType;
            }
            if (! empty($validated['search'])) {
                $filterParts[] = 'Search: '.trim((string) $validated['search']);
            }
            if (! empty($validated['user_id'])) {
                $filterParts[] = 'User ID: '.$validated['user_id'];
            } elseif (! empty($validated['user'])) {
                $filterParts[] = 'User: '.trim((string) $validated['user']);
            }
            if ($moduleFilter !== '') {
                $filterParts[] = 'Module: '.$moduleFilter;
            }

            $meta = [
                'company_name' => 'PT Toys City',
                'period_label' => $periodLabel,
                'filters_label' => empty($filterParts) ? 'Tidak ada filter tambahan' : implode(' | ', $filterParts),
                'actor_name' => $actor?->name ?? 'System',
                'actor_role' => $actorRoleLabel,
                'generated_at_wib' => $generatedAtWib,
            ];

            // Record export event in Audit Log
            $this->auditLogger->log('audit_log_exported', $actor, $request, [
                'format' => $format,
                'total_rows' => count($rowsArray),
                'filters' => array_filter([
                    'start_date' => $startDate,
                    'end_date' => $endDate,
                    'activity_type' => $activityType,
                    'search' => $validated['search'] ?? null,
                    'user_id' => $validated['user_id'] ?? null,
                    'user' => $validated['user'] ?? null,
                    'module' => $moduleFilter !== '' ? $moduleFilter : null,
                ], fn ($v) => $v !== null && $v !== ''),
            ]);

            $nowWib = Carbon::now('Asia/Jakarta');
            $startYmd = $startDate ? Carbon::parse($startDate)->format('Ymd') : $nowWib->copy()->subDays(6)->format('Ymd');
            $endYmd = $endDate ? Carbon::parse($endDate)->format('Ymd') : $nowWib->format('Ymd');
            $baseFilename = "audit-log_{$startYmd}-{$endYmd}";

            $meta['company_name'] = config('company.name', 'PT Toys City');
            $meta['printed_date_id'] = \App\Helpers\IndonesianDateHelper::formatDate($nowWib);
            $meta['generated_at_wib'] = \App\Helpers\IndonesianDateHelper::formatDateTimeWib($nowWib);

            if ($format === 'xlsx') {
                return Excel::download(
                    new AuditLogExport($rowsArray, $summary, $meta),
                    "{$baseFilename}.xlsx"
                );
            }

            $pdf = Pdf::loadView('pdf.audit-log-report', [
                'title' => 'LAPORAN AUDIT LOG AKTIVITAS PENGGUNA',
                'showSignature' => false,
                'infoRows' => [
                    ['label' => 'Periode', 'value' => $meta['period_label']],
                    ['label' => 'Filter', 'value' => $meta['filters_label']],
                    ['label' => 'Tanggal Cetak', 'value' => $meta['printed_date_id']],
                    ['label' => 'Total Baris', 'value' => number_format(count($rowsArray)).' aktivitas'],
                ],
                'rows' => $rowsArray,
                'summary' => $summary,
                'meta' => $meta,
            ])
                ->setOption('isRemoteEnabled', false)
                ->setOption('isPhpEnabled', true)
                ->setPaper('a4', 'landscape');

            return $pdf->download("{$baseFilename}.pdf");
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    /**
     * Build filtered query shared by index() and export().
     *
     * @param  array<string, mixed>  $validated
     */
    private function buildFilteredQuery(array $validated): Builder
    {
        $search = isset($validated['search']) ? trim((string) $validated['search']) : '';
        $activityType = $validated['activity_type'] ?? ($validated['action'] ?? 'all');
        $startDate = $validated['start_date'] ?? null;
        $endDate = $validated['end_date'] ?? null;
        $userId = isset($validated['user_id']) ? (int) $validated['user_id'] : null;
        $userFilter = isset($validated['user']) ? trim((string) $validated['user']) : '';

        // Default window: last 7 days when no date filter is specified
        if (! $startDate && ! $endDate) {
            $startDate = Carbon::now('Asia/Jakarta')->subDays(self::DEFAULT_RANGE_DAYS - 1)->toDateString();
        }

        $query = $this->buildBaseQuery();

        if ($startDate) {
            $startUtc = Carbon::parse($startDate, 'Asia/Jakarta')->startOfDay()->setTimezone('UTC');
            $query->where('created_at', '>=', $startUtc->format('Y-m-d H:i:s'));
        }
        if ($endDate) {
            $endUtc = Carbon::parse($endDate, 'Asia/Jakarta')->endOfDay()->setTimezone('UTC');
            $query->where('created_at', '<=', $endUtc->format('Y-m-d H:i:s'));
        }

        if ($userId) {
            $userIdExpr = $this->jsonInt('$.user.id');
            $query->whereRaw("{$userIdExpr} = ?", [$userId]);
        } elseif ($userFilter !== '') {
            $likeUser = '%'.$userFilter.'%';
            $matchingIds = User::withTrashed()
                ->where('name', 'like', $likeUser)
                ->orWhere('email', 'like', $likeUser)
                ->pluck('id')
                ->all();

            $nameExpr = $this->jsonVal('$.user.name');
            $emailExpr = $this->jsonVal('$.user.email');
            $payloadEmailExpr = $this->jsonVal('$.payload.email');
            $userIdExpr = $this->jsonInt('$.user.id');

            $query->where(function (Builder $q) use ($likeUser, $matchingIds, $nameExpr, $emailExpr, $payloadEmailExpr, $userIdExpr) {
                $q->whereRaw("LOWER({$nameExpr}) LIKE LOWER(?)", [$likeUser])
                    ->orWhereRaw("LOWER({$emailExpr}) LIKE LOWER(?)", [$likeUser])
                    ->orWhereRaw("LOWER({$payloadEmailExpr}) LIKE LOWER(?)", [$likeUser]);

                if (! empty($matchingIds)) {
                    $placeholders = implode(',', array_fill(0, count($matchingIds), '?'));
                    $q->orWhereRaw("{$userIdExpr} IN ({$placeholders})", $matchingIds);
                }
            });
        }

        if ($search !== '') {
            $like = '%'.$search.'%';

            $matchingUserIds = User::withTrashed()
                ->where('name', 'like', $like)
                ->orWhere('email', 'like', $like)
                ->pluck('id')
                ->all();

            $nameExpr = $this->jsonVal('$.user.name');
            $emailExpr = $this->jsonVal('$.user.email');
            $payloadEmailExpr = $this->jsonVal('$.payload.email');
            $ipExpr = $this->jsonVal('$.ip_address');
            $uriExpr = $this->jsonVal('$.uri');
            $userIdExpr = $this->jsonInt('$.user.id');

            $query->where(function (Builder $q) use ($like, $matchingUserIds, $nameExpr, $emailExpr, $payloadEmailExpr, $ipExpr, $uriExpr, $userIdExpr) {
                $q->whereRaw("LOWER({$nameExpr}) LIKE LOWER(?)", [$like])
                    ->orWhereRaw("LOWER({$emailExpr}) LIKE LOWER(?)", [$like])
                    ->orWhereRaw("LOWER({$payloadEmailExpr}) LIKE LOWER(?)", [$like])
                    ->orWhereRaw("LOWER({$ipExpr}) LIKE LOWER(?)", [$like])
                    ->orWhereRaw("LOWER({$uriExpr}) LIKE LOWER(?)", [$like]);

                if (! empty($matchingUserIds)) {
                    $placeholders = implode(',', array_fill(0, count($matchingUserIds), '?'));
                    $q->orWhereRaw("{$userIdExpr} IN ({$placeholders})", $matchingUserIds);
                }
            });
        }

        if ($activityType && $activityType !== 'all') {
            $this->applyActivityFilter($query, $activityType);
        }

        return $query;
    }

    /**
     * Decode JSON content and attach enriched user details in bulk.
     */
    private function enrichItems(Collection $items): void
    {
        $userIds = [];
        $emails = [];

        foreach ($items as $item) {
            $decoded = is_array($item->content)
                ? $item->content
                : (json_decode((string) $item->content, true) ?: []);
            $item->content = $decoded;

            if (! empty($decoded['user']['id'])) {
                $userIds[] = (int) $decoded['user']['id'];
            }
            if (! empty($decoded['user']['email'])) {
                $emails[] = strtolower((string) $decoded['user']['email']);
            }
            if (! empty($decoded['payload']['email']) && is_string($decoded['payload']['email'])) {
                $emails[] = strtolower($decoded['payload']['email']);
            }
        }

        $usersById = [];
        $usersByEmail = [];

        if (! empty($userIds) || ! empty($emails)) {
            $users = User::withTrashed()
                ->with('roles')
                ->where(function ($q) use ($userIds, $emails) {
                    if (! empty($userIds)) {
                        $q->whereIn('id', array_unique($userIds));
                    }
                    if (! empty($emails)) {
                        $q->orWhereIn('email', array_unique($emails));
                    }
                })
                ->get();

            foreach ($users as $u) {
                $formatted = [
                    'id' => $u->id,
                    'name' => $u->name,
                    'email' => $u->email,
                    'profile_photo' => $u->profile_photo,
                    'roles' => $u->roles->pluck('name')->values()->all(),
                    'is_deleted' => $u->trashed(),
                ];
                $usersById[$u->id] = $formatted;
                $usersByEmail[strtolower($u->email)] = $formatted;
            }
        }

        foreach ($items as $item) {
            $decoded = $item->content;
            $uid = isset($decoded['user']['id']) ? (int) $decoded['user']['id'] : null;
            $uEmail = strtolower((string) ($decoded['user']['email'] ?? $decoded['payload']['email'] ?? ''));

            if ($uid && isset($usersById[$uid])) {
                $item->enriched_user = $usersById[$uid];
            } elseif ($uEmail !== '' && isset($usersByEmail[$uEmail])) {
                $item->enriched_user = $usersByEmail[$uEmail];
            } else {
                $item->enriched_user = null;
            }
        }
    }

    /**
     * Build summary counters for exported audit report.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function buildExportSummary(array $rows): array
    {
        $loginSuccess = 0;
        $loginFailed = 0;
        $mfaEvents = 0;
        $sensitiveEvents = 0;
        $byActivity = [];

        foreach ($rows as $row) {
            $type = (string) ($row['activity']['type'] ?? 'other');
            $label = (string) ($row['activity']['label'] ?? 'Other');

            if ($type === 'login') {
                $loginSuccess++;
            } elseif ($type === 'failed_login') {
                $loginFailed++;
            }

            if (str_starts_with($type, 'mfa_')) {
                $mfaEvents++;
            }

            if (in_array($type, self::SENSITIVE_EVENT_TYPES, true)) {
                $sensitiveEvents++;
            }

            $byActivity[$label] = ($byActivity[$label] ?? 0) + 1;
        }

        arsort($byActivity);

        return [
            'total_events' => count($rows),
            'login_success' => $loginSuccess,
            'login_failed' => $loginFailed,
            'mfa_events' => $mfaEvents,
            'sensitive_events' => $sensitiveEvents,
            'by_activity' => $byActivity,
        ];
    }

    /**
     * Cross-DB JSON string extraction expression (supports MySQL and SQLite).
     */
    private function jsonVal(string $path): string
    {
        if (DB::getDriverName() === 'sqlite') {
            return "COALESCE(json_extract(content, '{$path}'), '')";
        }

        return "COALESCE(JSON_UNQUOTE(JSON_EXTRACT(content, '{$path}')), '')";
    }

    /**
     * Cross-DB JSON integer extraction expression.
     */
    private function jsonInt(string $path): string
    {
        if (DB::getDriverName() === 'sqlite') {
            return "CAST(json_extract(content, '{$path}') AS INTEGER)";
        }

        return "CAST(JSON_UNQUOTE(JSON_EXTRACT(content, '{$path}')) AS UNSIGNED)";
    }

    /**
     * Base query on permanent audit_logs table for HTTP requests & business events.
     */
    private function buildBaseQuery(): Builder
    {
        $methodExpr = $this->jsonVal('$.method');
        $uriExpr = $this->jsonVal('$.uri');
        $mfaEventExpr = $this->jsonVal('$.mfa_event');

        return DB::table('audit_logs')
            ->where('type', 'request')
            ->whereRaw("{$methodExpr} != 'OPTIONS'")
            ->whereRaw("{$uriExpr} NOT LIKE '%/api/v1/health%'")
            ->where(function (Builder $q) use ($uriExpr, $mfaEventExpr) {
                $q->whereRaw("{$uriExpr} NOT LIKE '%/cti/audit-logs%'")
                    ->orWhereRaw("{$mfaEventExpr} = 'audit_log_exported'");
            });
    }

    private function validateDateRange(array $validated): ?string
    {
        $start = $validated['start_date'] ?? null;
        $end = $validated['end_date'] ?? null;

        if ($start && $end) {
            $diffDays = Carbon::parse($start)->diffInDays(Carbon::parse($end), false);
            if ($diffDays > self::MAX_RANGE_DAYS) {
                return 'Date range cannot exceed '.self::MAX_RANGE_DAYS.' days.';
            }
        } elseif ($start && ! $end) {
            $diffDays = Carbon::parse($start)->diffInDays(Carbon::now('Asia/Jakarta'), false);
            if ($diffDays > self::MAX_RANGE_DAYS) {
                return 'Date range cannot exceed '.self::MAX_RANGE_DAYS.' days.';
            }
        }

        return null;
    }

    /**
     * Filter query by classified activity type.
     */
    private function applyActivityFilter(Builder $query, string $activityType): void
    {
        $methodExpr = $this->jsonVal('$.method');
        $uriExpr = $this->jsonVal('$.uri');
        $statusExpr = $this->jsonInt('$.response_status');

        switch ($activityType) {
            case 'auth':
                $query->where(function (Builder $q) use ($uriExpr) {
                    $q->where('category', 'auth')
                        ->orWhere(function (Builder $legacy) use ($uriExpr) {
                            $legacy->whereNull('category')
                                ->where(function (Builder $sub) use ($uriExpr) {
                                    $sub->whereRaw("({$uriExpr} LIKE '%/login%' OR {$uriExpr} LIKE '%/logout%' OR {$uriExpr} LIKE '%/mfa%' OR {$uriExpr} LIKE '%/change-password%' OR {$uriExpr} LIKE '%/account-security/%')")
                                        ->orWhereIn('event', [
                                            'login', 'logout', 'failed_login', 'account_temporarily_locked',
                                            'login_blocked_locked_account', 'password_changed', 'account_locked',
                                            'account_unlocked', 'account_deactivated', 'account_reactivated',
                                            'mfa_enabled', 'mfa_disabled', 'mfa_success', 'mfa_failed',
                                            'mfa_recovery_used', 'mfa_locked', 'mfa_reset', 'mfa_reset_by_admin',
                                        ]);
                                });
                        });
                });
                break;

            case 'export':
                $query->where(function (Builder $q) use ($uriExpr) {
                    $q->where('category', 'export')
                        ->orWhere(function (Builder $legacy) use ($uriExpr) {
                            $legacy->whereNull('category')
                                ->whereRaw("({$uriExpr} LIKE '%/export%' OR {$uriExpr} LIKE '%/sensitive-data%')");
                        });
                });
                break;

            case 'failed_login':
                $query->whereRaw("({$uriExpr} LIKE '%/login%' AND {$statusExpr} >= 400)");
                break;

            case 'login':
                $query->whereRaw("({$uriExpr} LIKE '%/login%' AND {$methodExpr} = 'POST' AND {$statusExpr} < 400)");
                break;

            case 'logout':
                $query->whereRaw("({$uriExpr} LIKE '%/logout%' AND {$methodExpr} = 'POST')");
                break;

            case 'delete':
                $query->where(function (Builder $q) use ($methodExpr, $uriExpr) {
                    $q->where('category', 'delete')
                        ->orWhere(function (Builder $legacy) use ($methodExpr, $uriExpr) {
                            $legacy->whereNull('category')
                                ->whereRaw("({$methodExpr} = 'DELETE' OR {$uriExpr} LIKE '%/remove-member%')");
                        });
                });
                break;

            case 'update':
                $query->where(function (Builder $q) use ($methodExpr, $uriExpr) {
                    $q->where('category', 'update')
                        ->orWhere(function (Builder $legacy) use ($methodExpr, $uriExpr) {
                            $legacy->whereNull('category')
                                ->whereRaw(
                                    "({$methodExpr} IN ('PUT', 'PATCH') OR ({$methodExpr} = 'POST' AND ({$uriExpr} LIKE '%/approve/%' OR {$uriExpr} LIKE '%/reject/%' OR {$uriExpr} LIKE '%/mark-as-paid%' OR {$uriExpr} LIKE '%/assign-permissions%' OR {$uriExpr} LIKE '%/check-out%')))"
                                );
                        });
                });
                break;

            case 'create':
                $query->where(function (Builder $q) use ($methodExpr, $uriExpr) {
                    $q->where('category', 'create')
                        ->orWhere(function (Builder $legacy) use ($methodExpr, $uriExpr) {
                            $legacy->whereNull('category')
                                ->whereRaw(
                                    "({$methodExpr} = 'POST' AND {$uriExpr} NOT LIKE '%/login%' AND {$uriExpr} NOT LIKE '%/logout%' AND {$uriExpr} NOT LIKE '%/remove-member%' AND {$uriExpr} NOT LIKE '%/approve/%' AND {$uriExpr} NOT LIKE '%/reject/%' AND {$uriExpr} NOT LIKE '%/mark-as-paid%' AND {$uriExpr} NOT LIKE '%/assign-permissions%' AND {$uriExpr} NOT LIKE '%/check-out%')"
                                );
                        });
                });
                break;

            case 'access':
                $query->whereRaw("{$methodExpr} = 'GET'");
                break;

            case 'mfa_enabled':
            case 'mfa_disabled':
            case 'mfa_success':
            case 'mfa_failed':
            case 'mfa_recovery_used':
            case 'mfa_locked':
            case 'mfa_reset':
            case 'account_deactivated':
            case 'account_reactivated':
            case 'team_member_removed':
            case 'team_lead_unassigned':
            case 'employee_exported':
            case 'sensitive_data_viewed':
            case 'project_member_removed':
            case 'payroll_report_exported':
            case 'report_exported':
            case 'department_created':
            case 'department_updated':
            case 'department_activated':
            case 'department_deactivated':
            case 'department_deleted':
            case 'audit_log_exported':
            case 'monitored_domain_created':
            case 'monitored_domain_updated':
            case 'monitored_domain_activated':
            case 'monitored_domain_deactivated':
            case 'monitored_domain_deleted':
            case 'store_deleted':
                $mfaEventExpr = $this->jsonVal('$.mfa_event');
                $query->whereRaw("{$mfaEventExpr} = ?", [$activityType]);
                break;
        }
    }
}
