<?php

namespace App\Repositories;

use App\DTOs\UserDto;
use App\Interfaces\UserRepositoryInterface;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;

class UserRepository implements UserRepositoryInterface
{
    public function getById(string $id): User
    {
        return User::findOrFail($id)->load(['roles']);
    }

    public function create(array $data): User
    {
        return DB::transaction(function () use ($data) {
            $roles = [];
            if (isset($data['roles'])) {
                $roles = $this->resolveRoleNames($data['roles']);
                $normalizedIncoming = array_map(fn ($r) => strtolower((string) $r), $roles);

                if (in_array('admin', $normalizedIncoming, true)) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'roles' => ['The admin role has been merged into super-admin and cannot be assigned.'],
                    ]);
                }

                if (in_array('super-admin', $roles, true)) {
                    $actor = auth()->user();
                    if (! $actor || ! $actor->hasRole('super-admin')) {
                        throw new HttpException(403, 'Only Super Admin can assign the super-admin role.');
                    }
                }
            }

            $userDto = UserDto::fromArray($data);
            $user = User::create($userDto->toArray());

            if (isset($data['profile_photo']) && $data['profile_photo'] instanceof \Illuminate\Http\UploadedFile) {
                $profilePhotoPath = \App\Helpers\SafeUploadHelper::storeImage($data['profile_photo'], 'users', 'public');
                $user->update(['profile_photo' => $profilePhotoPath]);
            }

            if (isset($data['roles'])) {
                $normalizedRoles = array_map(fn ($r) => strtolower((string) $r), (array) $roles);
                if (! empty(array_intersect($normalizedRoles, ['hr', 'finance']))) {
                    $store = $user->employeeProfile?->jobInformation?->store;
                    if ($store && $store->type !== \App\Models\Store::TYPE_HEAD_OFFICE) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'roles' => ['HR and Finance roles can only be assigned to Head Office employees.'],
                        ]);
                    }
                }
                $user->syncRoles($roles);
            }

            return $user;
        });
    }

    public function update(string $id, array $data): User
    {
        return DB::transaction(function () use ($id, $data) {
            $user = $this->getById($id);

            if (isset($data['roles'])) {
                $roles = $this->resolveRoleNames($data['roles']);
                $normalizedIncoming = array_map(fn ($r) => strtolower((string) $r), $roles);

                if (in_array('admin', $normalizedIncoming, true)) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'roles' => ['The admin role has been merged into super-admin and cannot be assigned.'],
                    ]);
                }

                $targetIsSuperAdmin = $user->hasRole('super-admin');
                $assigningSuperAdmin = in_array('super-admin', $roles, true);

                if ($targetIsSuperAdmin && ! $assigningSuperAdmin) {
                    throw new HttpException(403, 'Super Admin user role cannot be downgraded or removed.');
                }

                if ($assigningSuperAdmin && ! $targetIsSuperAdmin) {
                    $actor = auth()->user();
                    if (! $actor || ! $actor->hasRole('super-admin')) {
                        throw new HttpException(403, 'Only Super Admin can assign the super-admin role.');
                    }
                }
            }

            $existingPhoto = $user->profile_photo;
            $userDto = UserDto::fromArrayForUpdate($data, $user);
            $user->update($userDto->toArray());

            if (isset($data['profile_photo']) && $data['profile_photo'] instanceof \Illuminate\Http\UploadedFile) {
                if ($existingPhoto && Storage::disk('public')->exists($existingPhoto)) {
                    Storage::disk('public')->delete($existingPhoto);
                }

                $profilePhotoPath = \App\Helpers\SafeUploadHelper::storeImage($data['profile_photo'], 'users', 'public');
                $user->update(['profile_photo' => $profilePhotoPath]);
            }

            if (isset($data['roles'])) {
                $normalizedRoles = array_map(fn ($r) => strtolower((string) $r), (array) $roles);
                if (! empty(array_intersect($normalizedRoles, ['hr', 'finance']))) {
                    $store = $user->employeeProfile?->jobInformation?->store;
                    if ($store && $store->type !== \App\Models\Store::TYPE_HEAD_OFFICE) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'roles' => ['HR and Finance roles can only be assigned to Head Office employees.'],
                        ]);
                    }
                }
                $user->syncRoles($roles);
            }

            return $user;
        });
    }

    private function resolveRoleNames(array $rawRoles): array
    {
        return collect($rawRoles)
            ->map(function ($role) {
                if (is_numeric($role)) {
                    return optional(Role::find($role))->name;
                }

                return $role;
            })
            ->filter()
            ->values()
            ->all();
    }
}
