<?php

declare(strict_types=1);

use Capell\Admin\Actions\GrantDeclaredPermissionRolesAction;
use Capell\Blog\Manifest\BlogPermissionsContribution;
use Capell\Core\Support\TableName;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

it('gives an Author the upgrade creates the Blog writing defaults, and nothing destructive', function (): void {
    // Catches: an upgraded install where Blog's defaults were granted before Author existed.
    $set = (new BlogPermissionsContribution)->permissions();
    $editor = Role::findOrCreate('editor', 'web');
    $editor->forceFill(['created_at' => now()->subDays(2)])->save();

    foreach ($set->permissions as $permission) {
        Permission::findOrCreate($permission->key, 'web');
        DB::table(TableName::resolve('admin_permission_default_grants'))->insert([
            'package' => 'capell-app/blog',
            'permission' => $permission->key,
            'guard_name' => 'web',
            'granted_at' => now()->subDay(),
        ]);
    }

    $author = Role::findOrCreate('author', 'web');

    GrantDeclaredPermissionRolesAction::run(['capell-app/blog' => $set], 'web');

    $author = $author->fresh();
    expect($author?->hasPermissionTo('Create:Article', 'web'))->toBeTrue()
        ->and($author?->hasPermissionTo('Update:Article', 'web'))->toBeTrue()
        ->and($author?->hasPermissionTo('Delete:Article', 'web'))->toBeFalse()
        ->and($editor->fresh()?->hasPermissionTo('Create:Article', 'web'))->toBeFalse();
});
