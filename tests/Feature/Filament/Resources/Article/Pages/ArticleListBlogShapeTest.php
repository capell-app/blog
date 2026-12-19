<?php

declare(strict_types=1);

use Capell\Admin\Filament\ListKit\Widgets\ListKitStatsWidget;
use Capell\Admin\Filament\Resources\Pages\Widgets\ListPageAlertsWidget;
use Capell\Blog\Actions\BuildArticlePostingRhythmAction;
use Capell\Blog\Actions\UpdateArticleTagsAction;
use Capell\Blog\Filament\Resources\Articles\ArticleResource;
use Capell\Blog\Filament\Resources\Articles\Pages\EditArticle;
use Capell\Blog\Filament\Resources\Articles\Pages\ListArticles;
use Capell\Blog\Filament\Resources\Articles\Tables\ArticlePagesTable;
use Capell\Blog\Filament\Resources\Articles\Widgets\ArticlePostingRhythmWidget;
use Capell\Blog\Filament\Resources\Articles\Widgets\ArticleSeoOverviewWidget;
use Capell\Blog\Filament\Resources\Articles\Widgets\ArticleStatusTilesWidget;
use Capell\Blog\Models\Article;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Tags\Models\Tag;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\Select;
use Filament\Schemas\Schema;
use Filament\Tables\Enums\FiltersLayout;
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

test('the articles list shows article tiles, rhythm and SEO instead of the page widgets', function (): void {
    expect(ArticleResource::getWidgets())->toBe([
        ListPageAlertsWidget::class,
        ArticleStatusTilesWidget::class,
        ArticlePostingRhythmWidget::class,
        ArticleSeoOverviewWidget::class,
    ]);

    Article::factory()->withTranslations()->count(2)->create(['visible_from' => '2126-09-15 12:00:00']);
    Article::factory()->withTranslations()->count(3)->create(['visible_from' => '2026-09-01 00:00:00']);

    // Render the header widgets inside the list, as the browser's lazy load does, so a
    // header widget that cannot count articles fails the page here.
    Livewire\Livewire::withoutLazyLoading();

    $html = livewire(ListArticles::class)
        ->assertSuccessful()
        ->assertSeeLivewire(ArticleStatusTilesWidget::class) // @phpstan-ignore method.notFound
        ->assertSeeLivewire(ArticlePostingRhythmWidget::class)
        ->assertSeeLivewire(ArticleSeoOverviewWidget::class)
        ->assertDontSeeLivewire(ListKitStatsWidget::class)
        ->html();

    preg_match_all('/fi-wi-stats-overview-stat-label">\s*(.*?)\s*<.*?fi-wi-stats-overview-stat-value">\s*(.*?)\s*</s', $html, $tiles, PREG_SET_ORDER);

    expect(array_map(static fn (array $tile): string => html_entity_decode($tile[1]) . ': ' . html_entity_decode($tile[2]), $tiles))->toBe([
        'Drafts: 2',
        'Scheduled: 0',
        'Published: 3',
        'Needs attention: 5',
    ]);
});

test('status tiles count articles only and each opens the matching filter', function (): void {
    Page::factory()->withTranslations()->count(3)->create(['visible_from' => '2026-09-01 00:00:00']);
    readyArticle(['visible_from' => '2026-09-01 00:00:00']);
    $draft = Article::factory()->withTranslations()->create(['visible_from' => '2126-09-15 12:00:00']);
    $scheduled = Article::factory()->withTranslations()->create(['visible_from' => '2026-09-20 09:30:00']);
    Article::factory()->withTranslations()->create(['visible_from' => '2026-09-25 09:30:00']);

    $tiles = livewire(ArticleStatusTilesWidget::class)->assertSuccessful()->instance();
    assert($tiles instanceof ArticleStatusTilesWidget);
    $counts = $tiles->counts();

    expect($counts['draft'])->toBe(1)
        ->and($counts['scheduled'])->toBe(2)
        ->and($counts['published'])->toBe(1)
        ->and($counts['needs_attention'])->toBe(3)
        ->and($counts['next_scheduled']?->toDateTimeString())->toBe('2026-09-20 09:30:00');

    livewire(ArticleStatusTilesWidget::class)->assertSee('Next goes live 20 Sep 2026, 09:30');

    // Each tile's link opens the articles list narrowed to exactly the articles it counts.
    foreach (['draft', 'scheduled', 'published', 'needs_attention'] as $tile) {
        parse_str((string) parse_url($tiles->filterUrl($tile), PHP_URL_QUERY), $query);

        Livewire\Livewire::withQueryParams($query)->test(ListArticles::class)
            ->assertCountTableRecords($counts[$tile]);
    }

    livewire(ListArticles::class)
        ->filterTable(ArticlePagesTable::PUBLISH_STATUS_FILTER, 'draft')
        ->assertCountTableRecords(1)
        ->assertCanSeeTableRecords([$draft])
        ->filterTable(ArticlePagesTable::PUBLISH_STATUS_FILTER, 'scheduled')
        ->assertCountTableRecords(2)
        ->assertCanSeeTableRecords([$scheduled]);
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

    parse_str((string) parse_url((new ArticleStatusTilesWidget)->filterUrl('needs_attention'), PHP_URL_QUERY), $query);

    Livewire\Livewire::withQueryParams($query)->test(ListArticles::class)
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

test('the SEO panel counts articles, not pages, and starts collapsed', function (): void {
    Page::factory()->withTranslations()->count(4)->create();
    $described = readyArticle();
    mergeArticleMeta($described, ['title' => 'Same title']);
    $twin = Article::factory()->withTranslations()->create();
    mergeArticleMeta($twin, ['title' => 'Same title', 'description' => '']);

    $widget = livewire(ArticleSeoOverviewWidget::class)->assertSuccessful();
    $instance = $widget->instance();
    assert($instance instanceof ArticleSeoOverviewWidget);
    $overview = $instance->overview();

    expect($overview->total)->toBe(2)
        ->and($overview->missingDescription)->toBe(1)
        ->and($overview->missingTitle)->toBe(0)
        ->and($overview->duplicateTitles)->toBe(2);

    expect($widget->html())->toMatch('/isCollapsed:\s*true/');
});

test('a one-site editor sees only their sites\' authors and tags on the articles list', function (): void {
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
