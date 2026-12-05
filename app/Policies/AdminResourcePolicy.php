<?php

namespace App\Policies;

use App\Models\Administrator;
use App\Support\AdminAccess;
use Illuminate\Database\Eloquent\Model;

/**
 * Filament discovers the standard methods while the policy hook checks the requested model.
 */
final class AdminResourcePolicy
{
    public function before(mixed $user, string $ability, Model|string $resource): bool
    {
        $model = $resource instanceof Model ? $resource::class : $resource;
        $permissions = AdminAccess::MODELS[$model] ?? null;
        $required = $permissions[in_array($ability, ['view', 'viewAny'], true) ? 0 : 1] ?? null;

        return $user instanceof Administrator && $required !== null && $user->allows($required);
    }

    public function viewAny(Administrator $user): bool
    {
        return false;
    }

    public function view(Administrator $user): bool
    {
        return false;
    }

    public function create(Administrator $user): bool
    {
        return false;
    }

    public function update(Administrator $user): bool
    {
        return false;
    }

    public function delete(Administrator $user): bool
    {
        return false;
    }

    public function deleteAny(Administrator $user): bool
    {
        return false;
    }

    public function forceDelete(Administrator $user): bool
    {
        return false;
    }

    public function forceDeleteAny(Administrator $user): bool
    {
        return false;
    }

    public function reorder(Administrator $user): bool
    {
        return false;
    }

    public function replicate(Administrator $user): bool
    {
        return false;
    }

    public function restore(Administrator $user): bool
    {
        return false;
    }

    public function restoreAny(Administrator $user): bool
    {
        return false;
    }
}
