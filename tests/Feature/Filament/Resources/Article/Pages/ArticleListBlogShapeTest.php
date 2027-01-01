<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Extenders\ListTileExtender;
use Capell\Admin\Filament\ListKit\Widgets\ListKitStatsWidget;
use Capell\Admin\Filament\Resources\Pages\Widgets\ListPageAlertsWidget;
use Capell\Admin\Settings\AdminSettings;
use Capell\Blog\Actions\BuildArticlePostingRhythmAction;
use Capell\Blog\Actions\UpdateArticleTagsAction;
use Capell\Blog\Filament\Resources\Articles\ArticleResource;
use Capell\Blog\Filament\Resources\Articles\Pages\EditArticle;
use Capell\Blog\Filament\Resources\Articles\Pages\ListArticles;
use Capell\Blog\Filament\Resources\Articles\Tables\ArticlePagesTable;
use Capell\Blog\Filament\Resources\Articles\Widgets\ArticlePostingRhythmWidget;
use Capell\Blog\Models\Article;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Tags\Enums\TagTypeEnum;
use Capell\Tags\Models\Tag;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\Select;
use Filament\Schemas\Schema;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\Filter;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

use function Pest\Livewire\livewire;

use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class)
    ->group('page', 'article', 'blog-article-list');

beforeEach(function (): void {
    test()->actingAsAdmin();
    $this->travelTo(new CarbonImmutable('2026-09-15 12:00:00'));
});

/**
 * @param  array<string, mixed>  $meta
 */
function mergeArticleMeta(Article $article, array $meta): void
{
    $translation = $article->translation;
    assert($translation instanceof Translation);
    $translation->update(['meta' => [...($translation->meta ?? []), ...$meta]]);
}

/**
 * @return array<array-key, mixed>
 */
function articleListSelectOptions(Schema $schema, string $statePathPart): array
{
    foreach ($schema->getFlatComponents(withHidden: true) as $component) {
        if ($component instanceof Select && str_contains($component->getStatePath() ?? '', $statePathPart)) {
            return $component->getOptions();
        }
    }

    throw new RuntimeException('No select matches ' . $statePathPart . '.');
}

function articleListUser(string $name = 'Editor'): User
{
    $user = test()->createUser(['name' => $name]);
    throw_unless($user instanceof User, RuntimeException::class, 'Expected a test user.');

    return $user;
}

/**
 * @param  array<string, mixed>  $attributes
 */
function readyArticle(array $attributes = []): Article
{
    $article = Article::factory()->withTranslations()->create($attributes);
    mergeArticleMeta($article, ['summary' => 'A short excerpt.', 'description' => 'An SEO description.']);
    $article->addMedia(__DIR__ . '/../../../../../Fixtures/test-image.jpg')
        ->preservingOriginal()
        ->toMediaCollection('image');

    return $article->refresh();
}

test('the articles list has one row of tiles for articles, and no chart until it is wanted', function (): void {
    expect(ArticleResource::getWidgets())->toBe([ListPageAlertsWidget::class, ArticlePostingRhythmWidget::class]);

    Article::factory()->withTranslations()->count(2)->create(['visible_from' => '2126-09-15 12:00:00']);
    Article::factory()->withTranslations()->count(3)->create(['visible_from' => '2026-09-01 00:00:00']);
    Page::factory()->withTranslations()->count(4)->create(['visible_from' => '2026-09-01 00:00:00']);

    // Render the header widgets inside the list, as the browser's lazy load does, so a
    // header widget that cannot count articles fails the page here.
    Livewire\Livewire::withoutLazyLoading();

    $html = livewire(ListArticles::class)
        ->assertSuccessful()
        ->assertSeeLivewire(ListKitStatsWidget::class) // @phpstan-ignore method.notFound
        ->assertDontSeeLivewire(ArticlePostingRhythmWidget::class)
        ->html();

    preg_match_all('/fi-wi-stats-overview-stat-label">\s*(.*?)\s*<.*?fi-wi-stats-overview-stat-value">\s*(.*?)\s*</s', $html, $tiles, PREG_SET_ORDER);

    expect(array_map(static fn (array $tile): string => html_entity_decode($tile[1]) . ': ' . html_entity_decode($tile[2]), $tiles))->toBe([
        'Published: 3',
        'Draft: 2',
        'Scheduled: 0',
        'Needs attention: 5',
    ]);

    $settings = resolve(AdminSettings::class);
    $settings->show_list_charts = true;
    $settings->save();

    livewire(ListArticles::class)->assertSeeLivewire(ArticlePostingRhythmWidget::class); // @phpstan-ignore method.notFound
});

test('a tile of another package narrows the articles list with the filter it brings', function (): void {
    [$wanted, $other] = Article::factory()->withTranslations()->count(2)->create()->all();
    app()->instance('tests.list-tile', new readonly class($wanted->id) implements ListTileExtender
    {
        public function __construct(private int $id) {}

        public function tiles(string $resource, ?int $siteId): array
        {
            return $resource === ArticleResource::class ? [Stat::make('Worth a look', '1')] : [];
        }

        public function filters(string $resource): array
        {
            return $resource === ArticleResource::class
                ? [Filter::make('worth_a_look')->query(fn (Builder $query): Builder => $query->whereKey($this->id))]
                : [];
        }
    });
    app()->tag(['tests.list-tile'], ListTileExtender::TAG);
    Livewire\Livewire::withoutLazyLoading();

    livewire(ListArticles::class)
        ->assertSee('Worth a look')
        ->filterTable('worth_a_look')
        ->assertCanSeeTableRecords([$wanted])
        ->assertCanNotSeeTableRecords([$other]);
});

test('each tile opens exactly the articles it counts', function (): void {
    Page::factory()->withTranslations()->count(3)->create(['visible_from' => '2026-09-01 00:00:00']);
    readyArticle(['visible_from' => '2026-09-01 00:00:00']);
    Article::factory()->withTranslations()->create(['visible_from' => '2126-09-15 12:00:00']);
    Article::factory()->withTranslations()->create(['visible_from' => '2026-09-20 09:30:00']);
    Article::factory()->withTranslations()->create(['visible_from' => '2026-09-25 09:30:00']);
    $counts = [];

    /** @var Builder<Model> $articles */
    $articles = ArticleResource::listKitQuery();

    foreach (ArticleResource::listKitTiles() as $tile) {
        $counts[$tile->key] = $tile->count($articles);

        Livewire\Livewire::withQueryParams(['filters' => $tile->getFilters()])->test(ListArticles::class)
            ->assertCountTableRecords($counts[$tile->key]);
    }

    expect($counts)->toBe(['published' => 1, 'draft' => 1, 'scheduled' => 2, 'needs_attention' => 3]);
});

test('needs attention flags a missing image, excerpt or SEO description', function (): void {
    $ready = readyArticle();
    $noImage = Article::factory()->withTranslations()->create();
    mergeArticleMeta($noImage, ['summary' => 'Excerpt', 'description' => 'SEO']);
    $noExcerpt = readyArticle();
    mergeArticleMeta($noExcerpt, ['summary' => '']);
    $noDescription = readyArticle();
    mergeArticleMeta($noDescription, ['description' => null]);

    livewire(ListArticles::class)
        ->filterTable(ArticlePagesTable::NEEDS_ATTENTION_FILTER)
        ->assertCountTableRecords(3)
        ->assertCanSeeTableRecords([$noImage, $noExcerpt, $noDescription])
        ->assertCanNotSeeTableRecords([$ready]);
});

test('rows show the featured image, author, excerpt and clickable tag chips', function (): void {
    $article = readyArticle();
    $tag = Tag::factory()->create(['name' => ['en' => 'Release notes']]);
    $article->tags()->attach($tag);

    $component = livewire(ListArticles::class)
        ->assertTableColumnVisible('image')
        ->assertTableColumnVisible('author.name')
        ->assertTableColumnStateSet('author.name', $article->author?->getAttribute('name'), $article)
        ->assertSee('A short excerpt.')
        ->assertSeeHtml('wire:click="filterByTag(' . $tag->id . ')"')
        ->assertSee('Release notes');

    $instance = $component->instance();
    assert($instance instanceof ListArticles);
    expect(array_slice(array_keys($instance->getTable()->getColumns()), 0, 4))->toBe(['image', 'name', 'author.name', 'tag_chips'])
        ->and($instance->getTable()->getFiltersLayout())->toBe(FiltersLayout::AboveContentCollapsible);
});

test('clicking a tag chip filters the list by that tag', function (): void {
    $tag = Tag::factory()->create(['name' => ['en' => 'Guides']]);
    $tagged = Article::factory()->withTranslations()->create();
    $tagged->tags()->attach($tag);
    $other = Article::factory()->withTranslations()->create();

    livewire(ListArticles::class)
        ->assertCountTableRecords(2)
        ->call('filterByTag', $tag->id)
        ->assertCountTableRecords(1)
        ->assertCanSeeTableRecords([$tagged])
        ->assertCanNotSeeTableRecords([$other]);
});

test('bulk tag action adds and removes tags on the selected articles only', function (): void {
    $keep = Tag::factory()->create(['name' => ['en' => 'Keep']]);
    $news = Tag::factory()->create(['name' => ['en' => 'News']]);
    [$first, $second] = Article::factory()->withTranslations()->count(2)->create()->all();
    $untouched = Article::factory()->withTranslations()->create();
    $first->tags()->attach($keep);

    livewire(ListArticles::class)
        ->callTableBulkAction('updateTags', [$first, $second], ['mode' => 'add', 'tag_ids' => [$news->id]])
        ->assertHasNoTableBulkActionErrors();

    expect($first->tags()->pluck('tags.id')->sort()->values()->all())->toBe([$keep->id, $news->id])
        ->and($second->tags()->pluck('tags.id')->all())->toBe([$news->id])
        ->and($untouched->tags()->count())->toBe(0);

    livewire(ListArticles::class)
        ->callTableBulkAction('updateTags', [$first], ['mode' => 'remove', 'tag_ids' => [$news->id]]);

    expect($first->tags()->pluck('tags.id')->all())->toBe([$keep->id])
        ->and($second->tags()->pluck('tags.id')->all())->toBe([$news->id]);
});

test('posting rhythm counts published articles per month and days since the latest', function (): void {
    $settings = resolve(AdminSettings::class);
    $settings->show_list_charts = true;
    $settings->save();

    Article::factory()->withTranslations()->create(['visible_from' => '2026-09-10 08:00:00']);
    Article::factory()->withTranslations()->create(['visible_from' => '2026-09-01 08:00:00']);
    Article::factory()->withTranslations()->create(['visible_from' => '2026-03-05 08:00:00']);
    Article::factory()->withTranslations()->create(['visible_from' => '2025-08-05 08:00:00']);
    Article::factory()->withTranslations()->create(['visible_from' => '2026-09-30 08:00:00']);
    Article::factory()->withTranslations()->create(['visible_from' => '2126-09-15 12:00:00']);

    $rhythm = BuildArticlePostingRhythmAction::run();

    expect($rhythm->months)->toHaveCount(12)
        ->and(array_key_first($rhythm->months))->toBe('Oct 2025')
        ->and($rhythm->months['Sep 2026'])->toBe(2)
        ->and($rhythm->months['Mar 2026'])->toBe(1)
        ->and($rhythm->total())->toBe(3)
        ->and($rhythm->daysSinceLastPublished)->toBe(5);

    livewire(ArticlePostingRhythmWidget::class)->assertSee('Last published 5 days ago');
});

test("a one-site editor sees only their sites' authors and tags on the articles list", function (): void {
    [$site, $otherSite] = Site::factory()->count(2)->create()->all();
    throw_unless($site instanceof Site && $otherSite instanceof Site, RuntimeException::class, 'Expected two sites.');
    $localAuthor = articleListUser('Ada Localauthor');
    $foreignAuthor = articleListUser('Bea Foreignauthor');
    $local = Article::factory()->withTranslations()->create(['site_id' => $site->id]);
    $local->forceFill(['created_by' => $localAuthor->id, 'author_id' => $localAuthor->id])->saveQuietly();
    $foreign = Article::factory()->withTranslations()->create(['site_id' => $otherSite->id]);
    $foreign->forceFill(['created_by' => $foreignAuthor->id, 'author_id' => $foreignAuthor->id])->saveQuietly();
    Tag::factory()->create(['name' => ['en' => 'Sharedtag'], 'site_id' => null]);
    Tag::factory()->create(['name' => ['en' => 'Localtag'], 'site_id' => $site->id]);
    $foreignTag = Tag::factory()->create(['name' => ['en' => 'Foreigntag'], 'site_id' => $otherSite->id]);

    $editor = articleListUser();
    config()->set('permission.teams', true);
    resolve(PermissionRegistrar::class)->teams = true;
    Role::findOrCreate('article_editor', 'web');
    $editor->assignRoleForSite($site, 'article_editor');
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($site->id);
    test()->actingAs($editor);
    Gate::before(fn (): bool => true);

    $list = livewire(ListArticles::class)
        ->assertCanSeeTableRecords([$local])
        ->assertCanNotSeeTableRecords([$foreign])
        ->mountTableBulkAction('updateTags', [$local]);
    $page = $list->instance();
    assert($page instanceof ListArticles);
    $modal = $page->getSchema((string) $page->getMountedActionSchemaName());
    assert($modal instanceof Schema);

    expect(articleListSelectOptions($page->getTableFiltersForm(), ArticlePagesTable::AUTHOR_FILTER . '.value'))->toBe([$localAuthor->id => 'Ada Localauthor'])
        ->and(array_values(articleListSelectOptions($modal, 'tag_ids')))->toBe(['Localtag', 'Sharedtag'])
        ->and(array_values(articleListSelectOptions($page->getTableFiltersForm(), ArticlePagesTable::TAGS_FILTER . '.value')))->not->toContain('Foreigntag');

    expect(UpdateArticleTagsAction::run([$local], [$foreignTag->id], UpdateArticleTagsAction::ADD))->toBe(0)
        ->and($local->tags()->count())->toBe(0);
});

test('the editor sidebar checklist names each readiness item', function (): void {
    $article = Article::factory()->withTranslations()->create();
    mergeArticleMeta($article, ['summary' => 'An excerpt.']);

    $html = livewire(EditArticle::class, ['record' => $article->getRouteKey()])->assertSuccessful()->html();
    preg_match('/<ul[^>]*data-article-checklist[^>]*>(.*?)<\/ul>/s', $html, $checklist);

    expect($checklist[1] ?? '')->toContain('Featured image')
        ->toContain('Excerpt')
        ->toContain('SEO description')
        ->not->toContain('featured_image')
        ->not->toContain('seo_description');
});

test('the language and tag filters offer their choices for all sites and for one site', function (): void {
    // "All sites" is the tab the list opens on, and tags are looked up on articles.
    $english = Language::factory()->createOne(['name' => 'English']);
    $welsh = Language::factory()->createOne(['name' => 'Welsh']);
    $site = Site::factory()->withTranslations($english)->createOne();
    $otherSite = Site::factory()->withTranslations($welsh)->createOne();
    $tag = Tag::factory()->site($site)->type(TagTypeEnum::Page)->createOne();
    $otherTag = Tag::factory()->site($otherSite)->type(TagTypeEnum::Page)->createOne();
    Article::factory()->site($site)->withTranslations()->hasAttached($tag)->create();
    Article::factory()->site($otherSite)->withTranslations()->hasAttached($otherTag)->create();

    $offered = static function (string $tab, string $filter): array {
        $list = livewire(ListArticles::class)->call('loadTable')->set('activeTab', $tab)->assertOk()->instance();
        assert($list instanceof ListArticles);

        return array_keys(articleListSelectOptions($list->getTableFiltersForm(), $filter));
    };
    $siteTab = (string) $site->getKey();

    expect($offered('all', 'filter.language_id'))->toContain($english->id, $welsh->id)
        ->and($offered($siteTab, 'filter.language_id'))->toContain($english->id)->not->toContain($welsh->id)
        ->and($offered('all', ArticlePagesTable::TAGS_FILTER . '.value'))->toContain($tag->id, $otherTag->id)
        ->and($offered($siteTab, ArticlePagesTable::TAGS_FILTER . '.value'))->toContain($tag->id)->not->toContain($otherTag->id);
});
