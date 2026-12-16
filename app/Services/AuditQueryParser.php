<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class AuditQueryParser
{
    public const MAX_QUERY_LENGTH = 300;

    private const ALLOWED_FIELDS = [
        'status',
        'code',
        'user',
        'ip',
        'category',
        'event',
        'method',
    ];

    private const ALLOWED_CATEGORIES = ['auth', 'create', 'update', 'delete', 'export'];

    private const ALLOWED_METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];

    /**
     * Parse a Kibana-style search string into structured filters and free-text terms.
     *
     * @return array{filters: array<int, array{field: string, value: string}>, free_terms: array<int, string>}
     */
    public static function parse(string $rawQuery): array
    {
        $trimmed = trim(mb_substr($rawQuery, 0, self::MAX_QUERY_LENGTH));
        if ($trimmed === '') {
            return ['filters' => [], 'free_terms' => []];
        }

        // Split by whitespace while respecting double-quoted values like event:"login failed"
        preg_match_all('/(?:[^\s"]+|"[^"]*")+/', $trimmed, $matches);
        $tokens = $matches[0] ?? [];

        $filters = [];
        $freeTerms = [];

        foreach ($tokens as $token) {
            $token = trim($token);
            if ($token === '') {
                continue;
            }

            if (preg_match('/^([a-zA-Z_]+):(.+)$/', $token, $m) === 1) {
                $field = strtolower($m[1]);
                $value = trim($m[2], "\"' \t\n\r");

                if ($value !== '' && in_array($field, self::ALLOWED_FIELDS, true)) {
                    $filters[] = ['field' => $field, 'value' => $value];
                    continue;
                }
            }

            $cleanTerm = trim($token, "\"'");
            if ($cleanTerm !== '') {
                $freeTerms[] = $cleanTerm;
            }
        }

        return [
            'filters' => $filters,
            'free_terms' => $freeTerms,
        ];
    }

    /**
     * Apply parsed Kibana-style filters and free-text terms to an audit_logs Query Builder.
     * All values are strictly bound via placeholders (zero raw SQL interpolation from user input).
     */
    public static function apply(Builder $query, string $rawQuery): void
    {
        $parsed = self::parse($rawQuery);

        foreach ($parsed['filters'] as $filter) {
            self::applyFieldFilter($query, $filter['field'], $filter['value']);
        }

        foreach ($parsed['free_terms'] as $term) {
            self::applyFreeTextTerm($query, $term);
        }
    }

    /**
     * Apply structured filter parameters (category, status, code, method) safely with bound bindings.
     *
     * @param  array{category?: string|null, status?: string|null, code?: string|null, method?: string|null}  $filters
     */
    public static function applyStructuredFilters(Builder $query, array $filters): void
    {
        if (! empty($filters['category'])) {
            self::applyFieldFilter($query, 'category', (string) $filters['category']);
        }
        if (! empty($filters['status'])) {
            self::applyFieldFilter($query, 'status', (string) $filters['status']);
        }
        if (! empty($filters['code'])) {
            self::applyFieldFilter($query, 'code', (string) $filters['code']);
        }
        if (! empty($filters['method'])) {
            $methodRaw = strtoupper(trim((string) $filters['method']));
            if ($methodRaw === 'PUT,PATCH' || $methodRaw === 'PUT_PATCH') {
                $methodExpr = self::jsonVal('$.method');
                $query->where(function (Builder $q) use ($methodExpr) {
                    $q->whereIn('method', ['PUT', 'PATCH'])
                        ->orWhereRaw("UPPER({$methodExpr}) IN (?, ?)", ['PUT', 'PATCH']);
                });
            } else {
                self::applyFieldFilter($query, 'method', $methodRaw);
            }
        }
    }

    /**
     * Apply pure global free-text search (email, name, IP, event name, URI) without field:value syntax parsing.
     */
    public static function applyFreeText(Builder $query, string $rawText): void
    {
        $trimmed = trim(mb_substr($rawText, 0, self::MAX_QUERY_LENGTH));
        if ($trimmed === '') {
            return;
        }
        $terms = preg_split('/\s+/', $trimmed) ?: [];
        foreach ($terms as $term) {
            $term = trim($term);
            if ($term !== '') {
                self::applyFreeTextTerm($query, $term);
            }
        }
    }

    private static function applyFieldFilter(Builder $query, string $field, string $value): void
    {
        $statusExpr = self::statusExpr();
        $ipExpr = self::jsonVal('$.ip_address');
        $emailExpr = self::jsonVal('$.user.email');
        $payloadEmailExpr = self::jsonVal('$.payload.email');
        $userIdExpr = self::jsonInt('$.user.id');
        $mfaEventExpr = self::jsonVal('$.mfa_event');
        $uriExpr = self::jsonVal('$.uri');
        $methodExpr = self::jsonVal('$.method');

        switch ($field) {
            case 'status':
                $v = strtolower($value);
                if ($v === 'success') {
                    $query->whereRaw("{$statusExpr} >= ? AND {$statusExpr} < ?", [200, 400]);
                } elseif ($v === 'failed' || $v === 'fail' || $v === 'error') {
                    $query->whereRaw("{$statusExpr} >= ?", [400]);
                } else {
                    self::applyFreeTextTerm($query, "{$field}:{$value}");
                }
                break;

            case 'code':
                $v = strtolower($value);
                if (preg_match('/^(\d{3})$/', $v, $m) === 1) {
                    $code = (int) $m[1];
                    $query->whereRaw("{$statusExpr} = ?", [$code]);
                } elseif (preg_match('/^([1-5])xx$/', $v, $m) === 1) {
                    $min = ((int) $m[1]) * 100;
                    $max = $min + 99;
                    $query->whereRaw("{$statusExpr} BETWEEN ? AND ?", [$min, $max]);
                } else {
                    self::applyFreeTextTerm($query, "{$field}:{$value}");
                }
                break;

            case 'category':
                $v = strtolower($value);
                if (in_array($v, self::ALLOWED_CATEGORIES, true)) {
                    $query->where('category', $v);
                } else {
                    self::applyFreeTextTerm($query, "{$field}:{$value}");
                }
                break;

            case 'method':
                $v = strtoupper($value);
                if (in_array($v, self::ALLOWED_METHODS, true)) {
                    $query->where(function (Builder $q) use ($v, $methodExpr) {
                        $q->where('method', $v)
                            ->orWhereRaw("UPPER({$methodExpr}) = ?", [$v]);
                    });
                } else {
                    self::applyFreeTextTerm($query, "{$field}:{$value}");
                }
                break;

            case 'ip':
                $like = $value.'%';
                $contains = '%'.$value.'%';
                $query->where(function (Builder $q) use ($ipExpr, $like, $contains) {
                    $q->whereRaw("LOWER({$ipExpr}) LIKE LOWER(?)", [$like])
                        ->orWhereRaw("LOWER({$ipExpr}) LIKE LOWER(?)", [$contains]);
                });
                break;

            case 'user':
                $like = '%'.$value.'%';
                $matchingIds = User::withTrashed()
                    ->where('email', 'like', $like)
                    ->orWhere('name', 'like', $like)
                    ->pluck('id')
                    ->all();

                $query->where(function (Builder $q) use ($like, $matchingIds, $emailExpr, $payloadEmailExpr, $userIdExpr) {
                    $q->whereRaw("LOWER({$emailExpr}) LIKE LOWER(?)", [$like])
                        ->orWhereRaw("LOWER({$payloadEmailExpr}) LIKE LOWER(?)", [$like]);

                    if (! empty($matchingIds)) {
                        $q->orWhereIn('user_id', $matchingIds);
                        $placeholders = implode(',', array_fill(0, count($matchingIds), '?'));
                        $q->orWhereRaw("{$userIdExpr} IN ({$placeholders})", $matchingIds);
                    }
                });
                break;

            case 'event':
                $normalized = str_replace(' ', '_', strtolower($value));
                $likeRaw = '%'.strtolower($value).'%';
                $likeNorm = '%'.$normalized.'%';
                $query->where(function (Builder $q) use ($likeRaw, $likeNorm, $mfaEventExpr, $uriExpr) {
                    $q->whereRaw('LOWER(COALESCE(event, \'\')) LIKE ?', [$likeNorm])
                        ->orWhereRaw('LOWER(COALESCE(event, \'\')) LIKE ?', [$likeRaw])
                        ->orWhereRaw("LOWER({$mfaEventExpr}) LIKE ?", [$likeNorm])
                        ->orWhereRaw("LOWER({$mfaEventExpr}) LIKE ?", [$likeRaw])
                        ->orWhereRaw("LOWER({$uriExpr}) LIKE ?", [$likeRaw]);
                });
                break;
        }
    }

    private static function applyFreeTextTerm(Builder $query, string $term): void
    {
        $like = '%'.$term.'%';
        $matchingUserIds = User::withTrashed()
            ->where('name', 'like', $like)
            ->orWhere('email', 'like', $like)
            ->pluck('id')
            ->all();

        $nameExpr = self::jsonVal('$.user.name');
        $emailExpr = self::jsonVal('$.user.email');
        $payloadEmailExpr = self::jsonVal('$.payload.email');
        $ipExpr = self::jsonVal('$.ip_address');
        $uriExpr = self::jsonVal('$.uri');
        $mfaEventExpr = self::jsonVal('$.mfa_event');
        $userIdExpr = self::jsonInt('$.user.id');

        $query->where(function (Builder $q) use ($like, $matchingUserIds, $nameExpr, $emailExpr, $payloadEmailExpr, $ipExpr, $uriExpr, $mfaEventExpr, $userIdExpr) {
            $q->whereRaw("LOWER({$nameExpr}) LIKE LOWER(?)", [$like])
                ->orWhereRaw("LOWER({$emailExpr}) LIKE LOWER(?)", [$like])
                ->orWhereRaw("LOWER({$payloadEmailExpr}) LIKE LOWER(?)", [$like])
                ->orWhereRaw("LOWER({$ipExpr}) LIKE LOWER(?)", [$like])
                ->orWhereRaw("LOWER({$uriExpr}) LIKE LOWER(?)", [$like])
                ->orWhereRaw("LOWER({$mfaEventExpr}) LIKE LOWER(?)", [$like])
                ->orWhereRaw("LOWER(COALESCE(event, '')) LIKE LOWER(?)", [$like]);

            if (! empty($matchingUserIds)) {
                $q->orWhereIn('user_id', $matchingUserIds);
                $placeholders = implode(',', array_fill(0, count($matchingUserIds), '?'));
                $q->orWhereRaw("{$userIdExpr} IN ({$placeholders})", $matchingUserIds);
            }
        });
    }

    private static function statusExpr(): string
    {
        $jsonStatus = self::jsonInt('$.response_status');

        return "COALESCE(response_status, {$jsonStatus}, 0)";
    }

    private static function jsonVal(string $path): string
    {
        if (DB::getDriverName() === 'sqlite') {
            return "COALESCE(json_extract(content, '{$path}'), '')";
        }

        return "COALESCE(JSON_UNQUOTE(JSON_EXTRACT(content, '{$path}')), '')";
    }

    private static function jsonInt(string $path): string
    {
        if (DB::getDriverName() === 'sqlite') {
            return "CAST(json_extract(content, '{$path}') AS INTEGER)";
        }

        return "CAST(JSON_UNQUOTE(JSON_EXTRACT(content, '{$path}')) AS UNSIGNED)";
    }
}
