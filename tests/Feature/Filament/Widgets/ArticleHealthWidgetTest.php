<?php

declare(strict_types=1);

use Capell\Blog\Filament\Widgets\ArticleHealthFilamentWidget;
use Capell\Core\Support\Permissions\DeveloperTools;
use Capell\Tests\Support\Concerns\CreatesAdminUser;

use function Pest\Livewire\livewire;

use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class)
    ->group('widget');

beforeEach(function (): void {
    Role::findOrCreate(config('capell.roles.administrator', 'administrator'));
});

it('renders for an administrator', function (): void {
    test()->actingAsRole(config('capell.roles.administrator', 'administrator'));

    livewire(ArticleHealthFilamentWidget::class)->assertOk();
});

it('rejects a person who has developer tools switched on but no permitted role', function (): void {
    test()->actingAs(test()->createUser([DeveloperTools::COLUMN => true]));

    livewire(ArticleHealthFilamentWidget::class)->assertForbidden();
});
