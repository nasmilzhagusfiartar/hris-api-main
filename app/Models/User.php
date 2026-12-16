<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;
use Symfony\Component\HttpKernel\Exception\HttpException;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasApiTokens, HasFactory, HasRoles, Notifiable, SoftDeletes;

    protected static function booted(): void
    {
        static::deleting(function (User $user): void {
            if ($user->hasRole('super-admin')) {
                $superAdminCount = static::role('super-admin', 'sanctum')->count();
                if ($superAdminCount <= 1) {
                    throw new HttpException(403, 'Cannot delete the last Super Admin in the system.');
                }
            }
        });
    }

    protected $attributes = [
        'is_active' => true,
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'profile_photo',
        'name',
        'email',
        'password',
        'is_active',
        'locked_at',
        'locked_by',
        'lock_reason',
        'must_change_password',
        'last_login_at',
        'last_login_ip',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'mfa_secret',
        'mfa_enabled_at',
        'mfa_recovery_codes',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'locked_at' => 'datetime',
            'must_change_password' => 'boolean',
            'last_login_at' => 'datetime',
            'mfa_secret' => 'encrypted',
            'mfa_enabled_at' => 'datetime',
            'mfa_recovery_codes' => 'encrypted:array',
        ];
    }

    public function isLocked(): bool
    {
        return $this->locked_at !== null;
    }

    public function lockedBy()
    {
        return $this->belongsTo(User::class, 'locked_by');
    }

    public function hasMfaEnabled(): bool
    {
        return $this->mfa_enabled_at !== null && ! empty($this->mfa_secret);
    }

    public function requiresMfa(): bool
    {
        if (! config('mfa.enabled', true)) {
            return false;
        }

        $enforcedRoles = config('mfa.enforce_roles', []);
        if (empty($enforcedRoles)) {
            return false;
        }

        $userRoles = $this->getRoleNames()
            ->map(static fn (string $role): string => strtolower($role))
            ->all();

        return count(array_intersect($userRoles, $enforcedRoles)) > 0;
    }

    public function employeeProfile()
    {
        return $this->hasOne(EmployeeProfile::class);
    }

    public function isVendorEmployee(): bool
    {
        $type = $this->employeeProfile?->jobInformation?->employment_type;

        return is_string($type) && strtolower($type) === 'vendor';
    }

    public function leadTeams()
    {
        return $this->hasMany(Team::class, 'team_lead_id');
    }

    public function headedStores()
    {
        return $this->hasMany(Store::class, 'head_user_id');
    }

    /**
     * Store IDs managed by this user:
     * - Stores where this user is designated as Store Head (head_user_id), PLUS
     * - The user's assigned store (job_information.store_id) when the user has the 'manager' role.
     *
     * @return array<int>
     */
    public function managedStoreIds(): array
    {
        $ids = Store::query()
            ->where('head_user_id', $this->id)
            ->where('type', Store::TYPE_STORE)
            ->where('is_active', true)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($this->hasRole('manager')) {
            $assignedStoreId = $this->employeeProfile?->jobInformation?->store_id;
            if ($assignedStoreId) {
                $assignedStore = Store::query()
                    ->where('id', (int) $assignedStoreId)
                    ->where('type', Store::TYPE_STORE)
                    ->where('is_active', true)
                    ->first(['id', 'type']);
                if ($assignedStore) {
                    $ids[] = (int) $assignedStore->id;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * True when user is a Store Manager (Kepala Toko) scoped strictly to their headed store(s).
     * Global roles (super-admin, admin, hr, finance) are never restricted by store.
     */
    public function isStoreHead(): bool
    {
        if (! $this->hasRole('manager')) {
            return false;
        }

        if ($this->hasAnyRole(['super-admin', 'admin', 'hr', 'finance'])) {
            return false;
        }

        return count($this->managedStoreIds()) > 0;
    }

    /**
     * Store IDs accessible by this user when scoped to a store location.
     * Returns null for org-wide roles; returns [] for managers without an assigned store location.
     *
     * @return array<int>|null
     */
    public function scopedStoreIds(): ?array
    {
        if ($this->hasAnyRole(['super-admin', 'admin', 'hr', 'finance'])) {
            return null;
        }

        if ($this->hasRole('manager')) {
            return $this->managedStoreIds();
        }

        $managed = $this->managedStoreIds();
        if (count($managed) > 0) {
            return $managed;
        }

        $assignedStore = $this->employeeProfile?->jobInformation?->store;
        if ($assignedStore && $assignedStore->type === Store::TYPE_STORE) {
            return [(int) $assignedStore->id];
        }

        return null;
    }
}
