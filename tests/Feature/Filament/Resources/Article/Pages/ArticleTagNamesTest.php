<?php

declare(strict_types=1);

use Capell\Admin\Actions\AssignPermissionsToRole;
use Capell\Admin\Actions\EnsureCapellPermissionsAction;
use Capell\Admin\Actions\SeedDefaultRolesAction;
use Capell\Admin\Enums\PageEnum;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Enums\RolePreset;
use Capell\Blog\Filament\Resources\Articles\Pages\EditArticle;
use Capell\Blog\Models\Article;
use Capell\Core\Models\Site;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\Tags\Filament\Resources\Tags\Pages\EditTag;
use Capell\Tags\Models\Tag;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class)->group('article', 'tag');

beforeEach(function (): void {
    config(['permission.teams' => true, 'auth.providers.users.model' => User::class]);
    resolve(PermissionRegistrar::class)->teams = true;
    AssignPermissionsToRole::run(resources: ResourceEnum::cases(), pages: PageEnum::cases());
    EnsureCapellPermissionsAction::run();
    SeedDefaultRolesAction::run();

    $author = Role::query()->where('name', RolePreset::Author->roleName())->firstOrFail();
    foreach (['ViewAny', 'View', 'Create', 'Update'] as $right) {
        $author->givePermissionTo(Permission::findOrCreate($right . ':Article', 'web'));
    }

    $this->site = Site::factory()->withTranslations()->createOne();
    $this->author = User::factory()->createOne(['name' => 'Ada Author']);
    $this->author->assignRoleForSite($this->site, $author);
});

afterEach(function (): void {
    auth()->logout();
    config(['permission.teams' => false]);
    $registrar = resolve(PermissionRegistrar::class);
    $registrar->teams = false;
    $registrar->setPermissionsTeamId(null);
    $registrar->forgetCachedPermissions();
});

it('shows a tag typed on an article as typed on the tag screen', function (): void {
    $name = 'Fish <b>& chips</b>';
    $article = Article::factory()->for($this->site)->withTranslations()
        ->createOne(['name' => 'The village shop', 'visible_from' => PublishSentinel::draftValue(), 'visible_until' => null])
        ->refresh();

    resolve(PermissionRegistrar::class)->setPermissionsTeamId($this->site->id);
    test()->actingAs($this->author->refresh());

    Livewire::test(EditArticle::class, ['record' => $article->getRouteKey()])
        ->fillForm(['tags' => [$name]])
        ->callAction('saveDraft')
        ->assertHasNoFormErrors();

    $tag = Tag::query()->get()->first(fn (Tag $tag): bool => in_array($name, $tag->getTranslations('name'), true));
    expect($tag)->toBeInstanceOf(Tag::class);
    assert($tag instanceof Tag);

    auth()->logout();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    test()->actingAsAdmin();

    Livewire::test(EditTag::class, ['record' => $tag->getRouteKey()])
        ->assertSuccessful()
        ->assertSee($name)
        ->assertDontSeeHtml('<b>& chips</b>');
});
