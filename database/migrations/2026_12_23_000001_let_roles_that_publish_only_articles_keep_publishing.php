<?php

declare(strict_types=1);

use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Policies\Concerns\ResolvesShieldPermission;
use Capell\Core\Enums\Install\InstallMode;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Publishing an article used to need only the right to edit it. It now needs the same publish right as a page.
 * A role that edits articles but not pages has never been asked about that right, so it is given it here and
 * keeps publishing articles; it still cannot touch a page, because publishing one also needs the right to edit
 * it. A role that edits pages keeps the answer it already has: Editors publish both, Authors neither.
 *
 * It runs once, so a role an administrator later takes the right from stays without it.
 */
return new class extends Migration
{
    use ResolvesShieldPermission;

    public function up(): void
    {
        // Capell inside somebody else's panel: the roles are that application's own, and it decides what they may do.
        if (InstallMode::isEmbedded()) {
            return;
        }

        // Permission names come from the Filament Shield configuration; without Shield there are no admin roles.
        if (! app()->bound('filament-shield')) {
            return;
        }

        if (! Schema::hasTable(config()->string('permission.table_names.permissions', 'permissions'))
            || ! Schema::hasTable(config()->string('permission.table_names.role_has_permissions', 'role_has_permissions'))) {
            return;
        }

        $updatePage = self::permission('update', 'Page');

        foreach (Permission::query()->where('name', self::permission('update', 'Article'))->get() as $updateArticle) {
            $roles = $updateArticle->roles()
                ->whereDoesntHave('permissions', fn ($permission) => $permission->where('name', $updatePage))
                ->with('permissions')
                ->get();

            foreach ($roles as $role) {
                if ($role instanceof Role) {
                    $role->givePermissionTo(Permission::findOrCreate(CapellPermission::PublishPage->name(), $updateArticle->guard_name));
                }
            }
        }

        resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Removing the grants would take publishing away from roles that had it.
    }
};
