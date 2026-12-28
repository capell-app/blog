<?php

declare(strict_types=1);

use Capell\Admin\Actions\AssignPermissionsToRole;
use Capell\Admin\Actions\EnsureCapellPermissionsAction;
use Capell\Admin\Actions\Publishing\CancelScheduledRecordUnpublishAction;
use Capell\Admin\Actions\Publishing\PublishRecordAction;
use Capell\Admin\Actions\Publishing\RevertRecordToDraftAction;
use Capell\Admin\Actions\Publishing\ScheduleRecordPublishAction;
use Capell\Admin\Actions\Publishing\ScheduleRecordUnpublishAction;
use Capell\Admin\Actions\Publishing\UnpublishRecordAction;
use Capell\Admin\Actions\SeedDefaultRolesAction;
use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Enums\PageEnum;
use Capell\Admin\Enums\PageStandingEnum;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Filament\Livewire\PublishStatusPanel;
use Capell\Admin\Filament\Resources\Media\Pages\EditMedia;
use Capell\Admin\Filament\Resources\Media\Pages\ListMedia;
use Capell\Blog\Actions\DuplicateArticleAction;
use Capell\Blog\Actions\QuickCreateArticleAction;
use Capell\Blog\Actions\UpdateArticleTagsAction;
use Capell\Blog\Filament\Resources\Articles\Pages\EditArticle;
use Capell\Blog\Filament\Resources\Articles\Pages\ListArticles;
use Capell\Blog\Models\Article;
use Capell\Blog\Support\Creator\BlogCreator;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Models\ContentLock;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Core\Models\Site;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\Tags\Models\Tag;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\TypedWords;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class)->group('article');

/*
 * Publishing, scheduling and taking down an article need the same right as for a page. An Author saves a draft
 * instead. These use the roles Capell creates, with the Blog rights they are given.
 */

beforeEach(function (): void {
    config(['permission.teams' => true, 'auth.providers.users.model' => User::class]);
    resolve(PermissionRegistrar::class)->teams = true;
    AssignPermissionsToRole::run(resources: ResourceEnum::cases(), pages: PageEnum::cases());
    EnsureCapellPermissionsAction::run();
    SeedDefaultRolesAction::run();

    foreach ([RolePreset::Author, RolePreset::Editor, RolePreset::Administrator] as $preset) {
        giveArticleRights(Role::query()->where('name', $preset->roleName())->firstOrFail());
    }

    $this->site = Site::factory()->withTranslations()->createOne();
    $this->author = blogColleague($this->site, 'Ada Author', RolePreset::Author->roleName());
    $this->editor = blogColleague($this->site, 'Ed Editor', RolePreset::Editor->roleName());
});

afterEach(function (): void {
    auth()->logout();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    resolve(PermissionRegistrar::class)->teams = false;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();

    app()->forgetInstance(PageReviewGuard::HANDLER);
});

/** Every article right but publishing, so a refusal is the publish right's and not another one's. */
function giveArticleRights(Role $role): Role
{
    foreach (['ViewAny', 'View', 'Create', 'Update', 'Delete', 'DeleteAny', 'Restore', 'RestoreAny', 'ForceDelete', 'ForceDeleteAny', 'Replicate'] as $right) {
        $role->givePermissionTo(Permission::findOrCreate($right . ':Article', 'web'));
    }

    return $role;
}

function blogColleague(Site $site, string $name, ?string $role): User
{
    $person = User::factory()->createOne(['name' => $name]);

    if ($role !== null) {
        $person->assignRoleForSite($site, Role::query()->where('name', $role)->firstOrFail());
    }

    return $person->refresh();
}

function signInBlogColleague(User $person, Site $site): void
{
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($site->id);
    test()->actingAs($person->refresh());
}

/** @param  array<string, mixed>  $attributes */
function articleOn(Site $site, array $attributes = []): Article
{
    return Article::factory()->for($site)->withTranslations()
        ->createOne(['name' => 'The village shop', 'visible_from' => now()->subDay(), 'visible_until' => null, ...$attributes])
        ->refresh();
}

/** @return array<string, mixed> What visitors get from the article. */
function whatReadersSee(Article $article): array
{
    $stored = Article::query()->withTrashed()->whereKey($article->getKey())->firstOrFail();

    return [
        ...collect($stored->getAttributes())->only(['name', 'visible_from', 'visible_until', 'deleted_at'])->all(),
        'tags' => $stored->tags()->allRelatedIds()->all(),
        'words' => $stored->translations()->orderBy('id')->toBase()->get(['title', 'content', 'meta'])->map(static fn (object $row): array => (array) $row)->all(),
    ];
}

function attemptArticleChange(Closure $change): void
{
    try {
        $change();
    } catch (AuthorizationException) {
        // Refused outright, as a call that skips the screens should be.
    }
}

/** @return array<string, array{array<string, mixed>, Closure(Article, User): mixed}> */
function changesReadersWouldNotice(): array
{
    $draft = ['visible_from' => PublishSentinel::draftValue()];
    $scheduled = ['visible_from' => now()->addWeek()];
    $ending = ['visible_until' => now()->addWeek()];

    return [
        'publish' => [$draft, fn (Article $article, User $actor): mixed => PublishRecordAction::run($article, $actor)],
        'publish from the editor' => [$draft, fn (Article $article): mixed => Livewire::test(EditArticle::class, ['record' => $article->getRouteKey()])->call('saveAndPublish')],
        'publish by date' => [$draft, fn (Article $article): mixed => $article->update(['visible_from' => now()->subMinute()])],
        'schedule' => [$draft, fn (Article $article, User $actor): mixed => ScheduleRecordPublishAction::run($article, $actor, CarbonImmutable::now()->addDay())],
        'publish a scheduled article now' => [$scheduled, fn (Article $article, User $actor): mixed => PublishRecordAction::run($article, $actor)],
        'cancel a schedule' => [$scheduled, fn (Article $article, User $actor): mixed => RevertRecordToDraftAction::run($article, $actor)],
        'move back to draft' => [[], fn (Article $article, User $actor): mixed => RevertRecordToDraftAction::run($article, $actor)],
        'unpublish' => [[], fn (Article $article, User $actor): mixed => UnpublishRecordAction::run($article, $actor)],
        'schedule an end' => [[], fn (Article $article, User $actor): mixed => ScheduleRecordUnpublishAction::run($article, $actor, CarbonImmutable::now()->addDay())],
        'cancel an end' => [$ending, fn (Article $article, User $actor): mixed => CancelScheduledRecordUnpublishAction::run($article, $actor)],
        'save a live article' => [[], fn (Article $article): mixed => Livewire::test(EditArticle::class, ['record' => $article->getRouteKey()])->set('data.name', 'Changed')->call('save')],
        'write the end date' => [[], fn (Article $article): mixed => $article->update(['visible_until' => now()->subMinute()])],
        'delete' => [[], fn (Article $article): mixed => $article->delete()],
        'delete in bulk' => [[], fn (Article $article): mixed => Livewire::test(ListArticles::class)->callTableBulkAction('delete', [$article])],
        'tag in bulk' => [[], fn (Article $article): mixed => Livewire::test(ListArticles::class)->callTableBulkAction('updateTags', [$article], [
            'mode' => UpdateArticleTagsAction::ADD,
            'tag_ids' => [Tag::factory()->createOne(['site_id' => $article->site_id])->getKey()],
        ])],
    ];
}

it('refuses every way somebody without the publish right could change what readers see', function (string $change, string $who): void {
    [$attributes, $attempt] = changesReadersWouldNotice()[$change];
    $article = articleOn($this->site, $attributes);
    $before = whatReadersSee($article);
    $person = $who === 'author'
        ? $this->author
        : blogColleague($this->site, 'Cus Tom', giveArticleRights(Role::query()->firstOrCreate(['name' => 'blogger', 'guard_name' => 'web']))->name);
    signInBlogColleague($person, $this->site);

    attemptArticleChange(fn (): mixed => $attempt($article, $person));

    expect(whatReadersSee($article))->toBe($before);
})->with(array_keys(changesReadersWouldNotice()))->with(['author', 'custom role']);

it('lets an editor and an administrator make each of those changes', function (string $change, RolePreset $preset): void {
    [$attributes, $attempt] = changesReadersWouldNotice()[$change];
    $article = articleOn($this->site, $attributes);
    $before = whatReadersSee($article);
    $person = $preset === RolePreset::Editor ? $this->editor : blogColleague($this->site, 'Ann Admin', $preset->roleName());
    signInBlogColleague($person, $this->site);

    $attempt($article, $person);

    expect(whatReadersSee($article))->not->toBe($before);
})->with([
    'publish', 'publish by date', 'schedule', 'cancel a schedule', 'unpublish', 'save a live article', 'delete', 'delete in bulk', 'tag in bulk',
])->with([RolePreset::Editor, RolePreset::Administrator]);

it('refuses somebody with no role, and an editor of another site', function (string $who, array $attributes): void {
    $article = articleOn($this->site, $attributes);
    $before = whatReadersSee($article);
    $person = $who === 'no role'
        ? blogColleague($this->site, 'Nobody', null)
        : blogColleague(Site::factory()->createOne(), 'Eve Elsewhere', RolePreset::Editor->roleName());
    signInBlogColleague($person, $this->site);

    foreach ([
        fn (): mixed => $article->update(['visible_from' => now()->subHour(), 'visible_until' => now()->addHour()]),
        fn (): mixed => PublishRecordAction::run($article, $person),
        fn (): mixed => UnpublishRecordAction::run($article, $person),
    ] as $change) {
        attemptArticleChange($change);
        $article->refresh();
    }

    expect(whatReadersSee($article))->toBe($before)
        ->and(Gate::forUser($person)->allows('publish', $article))->toBeFalse();
})->with(['no role', 'another site'])->with([
    'live' => [[]],
    'draft' => [['visible_from' => PublishSentinel::draftValue()]],
]);

it('refuses to bring a live article back, or to create one live, without the publish right', function (): void {
    $article = articleOn($this->site);
    $article->delete();
    signInBlogColleague($this->author, $this->site);

    attemptArticleChange(fn (): mixed => $article->restore());
    attemptArticleChange(fn (): mixed => Article::query()->create([
        'name' => 'Live at once', 'site_id' => $this->site->getKey(), 'layout_id' => $article->layout_id, 'blueprint_id' => $article->blueprint_id,
    ]));

    expect(Gate::forUser($this->author)->allows('restore', $article))->toBeFalse()
        ->and(Gate::forUser($this->author)->allows('forceDelete', $article))->toBeFalse()
        ->and(Article::query()->count())->toBe(0);
});

it('gives an author Save draft as the one button on an article nobody can see yet', function (): void {
    $article = articleOn($this->site, ['visible_from' => PublishSentinel::draftValue()]);
    signInBlogColleague($this->author, $this->site);

    Livewire::test(EditArticle::class, ['record' => $article->getRouteKey()])
        ->assertActionVisible('saveDraft')
        ->assertActionHidden('save')
        ->assertActionHidden('sendForReview')
        ->assertActionHidden('schedulePage')
        ->fillForm(['name' => 'Written by Ada'])
        ->callAction('saveDraft')
        ->assertHasNoFormErrors();

    expect($article->refresh()->publishVisibilityState())->toBe(PublishVisibilityStateEnum::draft)
        ->and($article->name)->toBe('Written by Ada')
        ->and($this->editor->notifications()->count())->toBe(0);
});

it('keeps what an author changes on a live article in its draft, whether or not a package can hold changes to pages', function (bool $reviewPackage): void {
    if ($reviewPackage) {
        app()->instance(PageReviewGuard::HANDLER, new class
        {
            public function stageForReview(): never
            {
                throw new LogicException('Only a page has a copy to hold.');
            }
        });
    }

    $article = articleOn($this->site);
    signInBlogColleague($this->author, $this->site);

    Livewire::test(EditArticle::class, ['record' => $article->getRouteKey()])
        ->assertActionVisible('saveDraft')
        ->assertActionHidden('save')
        ->assertActionHidden('sendForReview')
        ->assertActionHidden('unpublishPage')
        ->assertActionHidden('schedulePage')
        ->assertActionHidden('delete')
        ->fillForm(['name' => 'Changed by Ada'])
        ->callAction('saveDraft')
        ->assertHasNoFormErrors();

    expect($article->refresh()->name)->toBe('The village shop')
        ->and(PageDraft::of($article)?->parts['form']['name'] ?? null)->toBe('Changed by Ada');

    // Ada closes the form.
    ContentLock::query()->delete();
    signInBlogColleague($this->editor, $this->site);
    Livewire::test(EditArticle::class, ['record' => $article->getRouteKey()])
        ->assertSet('data.name', 'Changed by Ada')
        ->assertActionHasLabel('save', __('capell-admin::page_saving.publish'))
        ->callAction('save')
        ->assertHasNoFormErrors()
        ->assertActionHasLabel('save', __('capell-admin::page_saving.save'));

    expect($article->refresh()->name)->toBe('Changed by Ada')
        ->and(PageDraft::of($article))->toBeNull();
})->with(['nothing to hold changes' => false, 'a review package' => true]);

it('lets an author write, copy and delete an article nobody can see yet', function (): void {
    $live = articleOn($this->site);
    resolve(BlogCreator::class)->createArticleLayout();
    signInBlogColleague($this->author, $this->site);

    $copy = DuplicateArticleAction::run($live);
    $new = QuickCreateArticleAction::run('A new story', null, $this->site->getKey(), $live->translations()->firstOrFail()->language_id);

    expect($copy->publishVisibilityState())->toBe(PublishVisibilityStateEnum::draft)
        ->and($new->publishVisibilityState())->toBe(PublishVisibilityStateEnum::draft);

    $copy->delete();

    expect($copy->trashed())->toBeTrue();
});

it('lets an author publish articles once an owner gives the role the publish right', function (): void {
    Role::query()->where('name', RolePreset::Author->roleName())->firstOrFail()->givePermissionTo(CapellPermission::PublishPage->name());
    $article = articleOn($this->site, ['visible_from' => PublishSentinel::draftValue()]);
    signInBlogColleague($this->author, $this->site);

    Livewire::test(EditArticle::class, ['record' => $article->getRouteKey()])
        ->assertActionHidden('sendForReview')
        ->assertActionHasLabel('save', __('capell-admin::page_saving.publish'));
    PublishRecordAction::run($article, $this->author);

    expect($article->refresh()->publishVisibilityState())->toBe(PublishVisibilityStateEnum::published);
});

it('has the picture of a live article follow the same review, and lets an author change the one on a draft', function (): void {
    Storage::fake('public');
    Storage::fake('local');
    config(['capell.media.model' => Media::class, 'media-library.media_model' => Media::class]);
    [$onLive, $onDraft] = array_map(static fn (Article $article): Media => Media::query()->whereKey(
        $article->addMedia(UploadedFile::fake()->createWithContent('menu.txt', 'the first file'))->toMediaCollection('image')->getKey(),
    )->firstOrFail(), [articleOn($this->site), articleOn($this->site, ['name' => 'Not yet', 'visible_from' => PublishSentinel::draftValue()])]);
    $bytes = static fn (Media $media): ?string => Storage::disk($media->disk)->get($media->refresh()->getPathRelativeToRoot());
    $replace = static fn (Media $media): mixed => Livewire::test(ListMedia::class)
        ->callTableAction('replace-file', $media, data: ['replacement' => [UploadedFile::fake()->createWithContent('new.txt', 'a new file')]]);

    signInBlogColleague($this->author, $this->site);
    $replace($onLive);
    $replace($onDraft);
    expect($bytes($onLive))->toBe('the first file')
        ->and($bytes($onDraft))->toBe('a new file')
        ->and(fn (): mixed => $onLive->delete())->toThrow(AuthorizationException::class);
    Livewire::test(EditMedia::class, ['record' => $onLive->getRouteKey()])->assertSee('Ask Ed Editor.')->assertFormFieldDisabled('name');

    signInBlogColleague($this->editor, $this->site);
    $replace($onLive);
    expect($bytes($onLive))->toBe('a new file');
});

it('gives an author back the words typed after saving, once an editor has published the article', function (): void {
    $article = articleOn($this->site, ['visible_from' => PublishSentinel::draftValue()]);
    signInBlogColleague($this->author, $this->site);
    Livewire::test(EditArticle::class, ['record' => $article->getRouteKey()])->callAction('saveDraft')
        ->set('data.name', 'One more line')->call('autosave');

    signInBlogColleague($this->editor, $this->site);
    PublishRecordAction::run(Article::query()->whereKey($article->getKey())->firstOrFail(), $this->editor);

    signInBlogColleague($this->author, $this->site);
    Livewire::test(EditArticle::class, ['record' => $article->getRouteKey()])
        ->assertSet('data.name', 'The village shop');
    expect(TypedWords::of($article)?->payload['name'] ?? null)->toBe('One more line');
});

it('gives an article the same one button and menu as a page, with Duplicate below the line', function (string $state, string $main, array $menu): void {
    $article = articleOn($this->site, $state === 'draft' ? ['visible_from' => PublishSentinel::draftValue()] : []);
    signInBlogColleague($this->editor, $this->site);

    if ($state === 'waiting') {
        Livewire::test(EditArticle::class, ['record' => $article->getRouteKey()])->set('data.name', 'Kept for later')->callAction('saveDraft');
    }

    $form = Livewire::test(EditArticle::class, ['record' => $article->getRouteKey()])
        ->assertActionHasLabel('save', __('capell-admin::page_saving.' . $main));
    $page = $form->instance();
    assert($page instanceof EditArticle);
    [$button, $arrow] = $page->getCachedHeaderActions();
    assert($button instanceof Action && $arrow instanceof ActionGroup);
    $shown = collect($arrow->getFlatActions())->filter(static fn (Action $action): bool => $action->isVisible())->keys()->all();

    expect($page->getCachedHeaderActions())->toHaveCount(2)
        ->and($button->getName())->toBe('save')
        ->and(array_slice($shown, 0, count($menu)))->toBe($menu)
        ->and(array_search('duplicateArticle', $shown, true))->toBeGreaterThanOrEqual(count($menu))
        ->and($page->standing())->toBe($state === 'draft' ? PageStandingEnum::Draft : PageStandingEnum::Live);

    // The Publish box says when it went live. Its buttons were a second way to publish, without what is typed.
    $box = Livewire::test(PublishStatusPanel::class, ['recordClass' => Article::class, 'recordId' => $article->getKey()])->instance();
    assert($box instanceof PublishStatusPanel);
    expect($box->showsActionBar())->toBeFalse();
})->with([
    'live' => ['live', 'save', ['saveDraft', 'schedulePage', 'unpublishPage']],
    'not live' => ['draft', 'publish', ['saveDraft', 'schedulePage']],
    'live with a draft' => ['waiting', 'publish', ['saveDraft', 'schedulePage', 'unpublishPage']],
]);

it('leaves the roles of an application Capell is part of as they are', function (): void {
    config(['capell.install.mode' => 'embedded']);
    $host = Role::query()->create(['name' => 'host-blogger', 'guard_name' => 'web']);
    $host->givePermissionTo('Update:Article');

    (require __DIR__ . '/../../../../../database/migrations/2026_12_23_000001_let_roles_that_publish_only_articles_keep_publishing.php')->up();

    expect($host->refresh()->permissions()->pluck('name')->all())->toBe(['Update:Article']);
});

it('keeps publishing for each of two roles that edit articles only, without reading their rights one by one', function (): void {
    $roles = array_map(
        static fn (string $name): Role => giveArticleRights(Role::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web'])),
        ['blogger', 'columnist'],
    );
    Model::preventLazyLoading();

    try {
        (require __DIR__ . '/../../../../../database/migrations/2026_12_23_000001_let_roles_that_publish_only_articles_keep_publishing.php')->up();
    } finally {
        Model::preventLazyLoading(false);
    }

    foreach ($roles as $role) {
        expect($role->refresh()->hasPermissionTo(CapellPermission::PublishPage->name()))->toBeTrue();
    }
});

it('keeps publishing on update for a role that edits articles only, and gives it nothing on pages', function (): void {
    $blogger = giveArticleRights(Role::query()->firstOrCreate(['name' => 'blogger', 'guard_name' => 'web']));
    $author = Role::query()->where('name', RolePreset::Author->roleName())->firstOrFail();
    $path = __DIR__ . '/../../../../../database/migrations/2026_12_23_000001_let_roles_that_publish_only_articles_keep_publishing.php';

    (require $path)->up();

    expect($blogger->refresh()->hasPermissionTo(CapellPermission::PublishPage->name()))->toBeTrue()
        ->and($author->refresh()->hasPermissionTo(CapellPermission::PublishPage->name()))->toBeFalse();

    $person = blogColleague($this->site, 'Cus Tom', 'blogger');
    $page = Page::factory()->site($this->site)->createOne();
    signInBlogColleague($person, $this->site);

    expect(Gate::forUser($person)->allows('publish', articleOn($this->site, ['visible_from' => PublishSentinel::draftValue()])))->toBeTrue()
        ->and(Gate::forUser($person)->allows('publish', $page))->toBeFalse();
});

it('offers a new article from an article, not a new page', function (): void {
    signInBlogColleague($this->editor, $this->site);

    Livewire::test(EditArticle::class, ['record' => articleOn($this->site)->getRouteKey()])
        ->assertActionHasLabel('create', __('capell-blog::generic.new_article'));
});
