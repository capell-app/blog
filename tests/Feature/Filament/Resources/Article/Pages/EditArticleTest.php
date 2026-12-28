<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Blog\Filament\Resources\Articles\ArticleResource;
use Capell\Blog\Filament\Resources\Articles\Pages\EditArticle;
use Capell\Blog\Models\Article;
use Capell\Blog\Support\Creator\BlogCreator;
use Capell\Core\Actions\Ai\RecordAiProvenanceAction;
use Capell\Core\Data\Ai\AiProvenanceRecordData;
use Capell\Core\Enums\AiDisclosure;
use Capell\Core\Events\PageUrlChanged;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Translation;
use Capell\Tags\Enums\TagTypeEnum;
use Capell\Tags\Models\Tag;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

use function Pest\Laravel\assertSoftDeleted;
use function Pest\Laravel\get;
use function Pest\Livewire\livewire;

use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class)
    ->group('page', 'article');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

test('can render article', function (): void {
    get(ArticleResource::getUrl('edit', [
        'record' => Article::factory()->create(),
    ]))->assertSuccessful();
});

test('offers the AI review on an article only while it has unreviewed AI-written fields', function (): void {
    $article = Article::factory()->create();

    livewire(EditArticle::class, ['record' => $article->getRouteKey()])
        ->assertActionHidden('review-ai-content');

    RecordAiProvenanceAction::run(new AiProvenanceRecordData($article, 'meta_description', AiDisclosure::Generated, capability: 'seo.meta-description'));

    livewire(EditArticle::class, ['record' => $article->getRouteKey()])
        ->assertActionVisible('review-ai-content')
        ->callAction('review-ai-content');

    livewire(EditArticle::class, ['record' => $article->getRouteKey()])
        ->assertActionHidden('review-ai-content');
});

test('can not render article', function (): void {
    test()->withoutExceptionHandling();

    // Required companions can provision real pages while the article's site is created.
    $article = Article::factory()->create(['id' => 999]);
    expect(Page::query()->whereKey($article->getKey())->exists())->toBeFalse();

    get(PageResource::getUrl('edit', [
        'record' => $article,
    ]));
})->throws(ModelNotFoundException::class);

test('can not render page', function (): void {
    test()->withoutExceptionHandling();

    get(ArticleResource::getUrl('edit', [
        'record' => Page::factory()->create(),
    ]));
})->throws(ModelNotFoundException::class);

it('can save', function (): void {
    $site = Site::factory()->hasSiteDomains()->create();
    $languages = $site->siteDomains->map->language_id;

    $page = Article::factory()->recycle($site)->create();

    $languages->each(function (int $languageId) use ($page): void {
        $page->translations()->save(
            Translation::factory()
                ->slug(Str::slug($page->name . ' ' . $languageId))
                ->make([
                    'language_id' => $languageId,
                    'title' => Str::title($page->name . ' ' . $languageId),
                ]),
        );
    });

    $page->refresh();

    $newData = Article::factory()->site($site)->make();

    livewire(EditArticle::class, [
        'record' => $page->getRouteKey(),
    ])
        ->assertSuccessful()
        ->assertSchemaStateSet([
            'name' => $page->name,
            'layout_id' => $page->layout->getKey(),
            'site_id' => $page->site->getKey(),
        ])
        ->fillForm([
            'name' => $newData->name,
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($page->refresh())
        ->name->toBe($newData->name);
});

it('emits the core page url changed event when an article slug changes', function (): void {
    $blogCreator = resolve(BlogCreator::class);

    $siteDomain = SiteDomain::factory()->default()->create([
        'domain' => 'blog.example.test',
        'path' => null,
        'scheme' => 'https',
    ]);
    $site = $siteDomain->site;
    $language = $siteDomain->language;

    $blogCreator->createBlogPage($site);
    $articleType = $blogCreator->createArticlePageType();
    $articleLayout = $blogCreator->createArticleLayout();

    $article = Article::factory()
        ->site($site)
        ->layout($articleLayout)
        ->type($articleType)
        ->withTranslations($site->languages)
        ->create(['name' => 'Original Article']);

    $pageUrl = $article->pageUrl;
    $translation = $article->translation;

    expect($pageUrl)->toBeInstanceOf(PageUrl::class)
        ->and($translation)->toBeInstanceOf(Translation::class)
        ->and($language)->not->toBeNull();

    $oldUrl = $pageUrl->url;

    Event::fake([PageUrlChanged::class]);

    $translation->forceFill([
        'meta' => [
            ...($translation->meta ?? []),
            'slug' => 'renamed-article',
        ],
    ])->save();

    Event::assertDispatched(
        PageUrlChanged::class,
        fn (PageUrlChanged $event): bool => $event->old_url === $oldUrl
            && $event->new_url === '/blog/renamed-article'
            && $event->site_id === $site->getKey()
            && $event->language_id === $language->getKey(),
    );
});

it('can delete', function (): void {
    $article = Article::factory()->create();

    livewire(EditArticle::class, [
        'record' => $article->getRouteKey(),
    ])
        ->assertSuccessful()
        ->callAction('delete')
        ->assertHasNoFormErrors();

    assertSoftDeleted($article, ['id' => $article->id]);
});

test('can edit article tags', function (): void {
    $tags = Tag::factory()
        ->count(3)
        ->type(TagTypeEnum::Page)
        ->sequence(fn (Sequence $sequence): array => [
            'name' => ['en' => 'Editable tag ' . $sequence->index],
            'slug' => ['en' => 'editable-tag-' . $sequence->index],
        ])
        ->create();
    $article = Article::factory()->hasAttached($tags->first())->withTranslations()->create();

    livewire(EditArticle::class, [
        'record' => $article->getRouteKey(),
    ])
        ->assertSuccessful()
        ->assertFormFieldExists('tags')
        ->fillForm([
            'tags' => $tags->pluck('name')->toArray(),
        ])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertSet('record', fn (Model $article): bool => $article instanceof Article);

    expect($article->refresh())->tags->toHaveCount(3);
});

it('lets a site editor credit only people they can see, and keep an existing author they cannot', function (): void {
    $article = Article::factory()->withTranslations()->create();
    $existingAuthor = $article->getAttribute('author_id');
    $editor = test()->createUser();
    assert($editor instanceof User);
    config()->set('permission.teams', true);
    resolve(PermissionRegistrar::class)->teams = true;
    $role = Role::query()->firstOrCreate(['name' => 'article-editor', 'guard_name' => 'web']);
    foreach (['ViewAny:Article', 'View:Article', 'Update:Article', 'Publish:Page'] as $name) {
        $role->givePermissionTo(Permission::findOrCreate($name, 'web'));
    }

    $site = $article->site()->firstOrFail();
    $editor->assignRoleForSite($site, $role);
    $colleague = User::factory()->create(['name' => 'Site Colleague']);
    $colleague->assignRoleForSite($site, $role);

    $outsider = User::factory()->create(['name' => 'Outside Person']);
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($article->site_id);
    test()->actingAs($editor);

    expect($existingAuthor)->not->toBeNull()->not->toBe($editor->getKey());

    livewire(EditArticle::class, ['record' => $article->getRouteKey()])
        ->call('save')
        ->assertHasNoFormErrors()
        ->fillForm(['author_id' => $outsider->getKey()])
        ->call('save')
        ->assertHasFormErrors(['author_id']);

    expect($article->refresh()->getAttribute('author_id'))->toBe($existingAuthor);

    livewire(EditArticle::class, ['record' => $article->getRouteKey()])
        ->fillForm(['author_id' => $colleague->getKey()])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($article->refresh()->getAttribute('author_id'))->toBe($colleague->getKey());
});

it('credits the record creator when the editor clears the author', function (): void {
    $creator = User::factory()->create(['name' => 'Creator Person']);
    $article = Article::factory()->state(['created_by' => $creator->getKey()])->withTranslations()->create();
    $article->forceFill(['author_id' => User::factory()->create()->getKey()])->saveQuietly();

    livewire(EditArticle::class, ['record' => $article->getRouteKey()])
        ->fillForm(['author_id' => null])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($article->refresh()->getAttribute('author_id'))->toBe($creator->getKey());
});

it('saves the author chosen in the editor without changing the record creator', function (): void {
    $creator = User::factory()->create(['name' => 'Creator Person']);
    $author = User::factory()->create(['name' => 'Chosen Writer']);
    $article = Article::factory()->state(['created_by' => $creator->getKey()])->withTranslations()->create();

    expect($article->refresh()->author_id)->toBe($creator->getKey());

    livewire(EditArticle::class, ['record' => $article->getRouteKey()])
        ->assertFormFieldExists('author_id')
        ->assertSchemaStateSet(['author_id' => $creator->getKey()])
        ->fillForm(['author_id' => $author->getKey()])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($article->refresh())
        ->author_id->toBe($author->getKey())
        ->created_by->toBe($creator->getKey());
});
