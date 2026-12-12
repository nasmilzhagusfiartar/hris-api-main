<?php

namespace App\Repositories;

use App\Interfaces\RoleRepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;

class RoleRepository implements RoleRepositoryInterface
{
    private const SYSTEM_ROLES = ['super-admin', 'admin', 'security', 'manager', 'hr', 'employee', 'finance'];

    public function getAll(
        ?string $search,
        ?int $limit,
        bool $execute
    ): Builder|Collection {
        $query = Role::with(['permissions'])
            ->withCount('permissions')
            ->where('guard_name', 'sanctum')
            ->where('name', '!=', 'admin')
            ->when($search, function ($q) use ($search) {
                $q->where('name', 'like', '%'.$search.'%');
            })
            ->orderBy('id', 'asc');

        if ($limit) {
            $query->take($limit);
        }

        if ($execute) {
            return $query->get();
        }

        return $query;
    }

    public function getAllPaginated(
        ?string $search,
        int $rowPerPage
    ): LengthAwarePaginator {
        $query = $this->getAll($search, null, false);

        return $query->paginate($rowPerPage);
    }

    public function getById(string|int $id): Role
    {
        return Role::with(['permissions'])
            ->withCount('permissions')
            ->where('guard_name', 'sanctum')
            ->where('name', '!=', 'admin')
            ->findOrFail($id);
    }

    public function create(array $data): Role
    {
        return DB::transaction(function () use ($data) {
            $role = Role::create([
                'name' => $data['name'],
                'guard_name' => 'sanctum',
            ]);

            if (! empty($data['permissions'])) {
                $role->syncPermissions($data['permissions']);
            }

            return $role->load(['permissions'])->loadCount('permissions');
        });
    }

    public function update(string|int $id, array $data): Role
    {
        return DB::transaction(function () use ($id, $data) {
            $role = $this->getById($id);

            if ($role->name === 'super-admin') {
                throw new HttpException(403, "Role 'super-admin' cannot be renamed or modified.");
            }

            $role->update([
                'name' => $data['name'],
            ]);

            return $role->load(['permissions'])->loadCount('permissions');
        });
    }

    public function delete(string|int $id): bool
    {
        return DB::transaction(function () use ($id) {
            $role = $this->getById($id);

            if ($role->name === 'super-admin') {
                throw new HttpException(403, "Role 'super-admin' cannot be deleted.");
            }

            if (in_array($role->name, self::SYSTEM_ROLES)) {
                throw new \Exception("System role '{$role->name}' cannot be deleted.");
            }

            return (bool) $role->delete();
        });
    }

    public function syncPermissions(string|int $id, array $permissions): Role
    {
        return DB::transaction(function () use ($id, $permissions) {
            $role = $this->getById($id);

            if ($role->name === 'super-admin') {
                throw new HttpException(403, "Permissions for role 'super-admin' cannot be modified.");
            }

            $role->syncPermissions($permissions);

            return $role->load(['permissions'])->loadCount('permissions');
        });
    }
}
