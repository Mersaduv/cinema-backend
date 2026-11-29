<?php

use App\Models\Permission;
use App\Models\Role;
use App\Support\AdminPermissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (AdminPermissions::all() as $permissionData) {
            Permission::updateOrCreate(
                ['slug' => $permissionData['slug']],
                $permissionData
            );
        }

        if (! Schema::hasTable('roles') || ! Schema::hasTable('permission_role')) {
            return;
        }

        $permissionsBySlug = Permission::query()
            ->get(['id', 'slug'])
            ->keyBy('slug');

        foreach (AdminPermissions::roleDefaults() as $roleSlug => $permissionSlugs) {
            $role = Role::query()->where('slug', $roleSlug)->first();
            if (! $role) {
                continue;
            }

            $ids = [];
            foreach ($permissionSlugs as $slug) {
                $id = $permissionsBySlug[$slug]->id ?? null;
                if ($id) {
                    $ids[] = $id;
                }
            }

            $role->permissions()->sync($ids);
        }
    }

    public function down(): void
    {
        // Keep write permissions; no destructive rollback.
    }
};
