<?php

declare(strict_types=1);

use Capell\Blog\Actions\EnsureBlogPublishingSurfaceAction;
use Capell\Blog\Actions\GenerateArchiveUrlAction;
use Capell\Blog\Data\ArchiveMonthData;
use Capell\Blog\Data\BlogPublishingSurfaceRequestData;
use Capell\Blog\Models\Article;
use Capell\Blog\Support\BlogFrontendRuntimeManifestContributor;
use Capell\Blog\Support\Creator\BlogCreator;
use Capell\Core\Data\Rendering\FrontendRuntimeManifestData;
use Capell\Core\Enums\MediaCollectionEnum;
use Capell\Core\Enums\Rendering\RenderingStrategyEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Frontend\Data\FrontendContext;
use Capell\Frontend\Enums\CacheEnum;
use Capell\Frontend\Events\FrontendContextResolved;
use Capell\Frontend\Support\State\FrontendState;
use Capell\HtmlCache\Support\Telemetry\HtmlCacheRequestObservationStore;
use Capell\Tags\Enums\TagTypeEnum;
use Capell\Tags\Models\Tag;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\TestingFrontend;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Lottery;

use function Pest\Laravel\get;
use function PHPUnit\Framework\assertInstanceOf;
use function PHPUnit\Framework\assertIsArray;

uses(TestingFrontend::class);

beforeEach(function (): void {
    config(['capell.disable_cache_save_keys' => [CacheEnum::Pages->value . '-*']]);
});

test('rich article route stays inside the public query budget', function (bool $sampleObservation, int $budget): void {
    $fixture = blogRichRouteQueryBudgetFixture(articleCount: 8);

    $queryCount = blogMeasurePublicRouteQueries($fixture['article_url'], $sampleObservation);

    // Localized public media metadata and port-aware site-domain resolution
    // add bounded hydration to the page, site logo, and article image paths.
    // Each cold page model takes its URL and translation languages from the
    // request language, so the languages table is read once, by site resolution.
    expect($queryCount)->toBeLessThanOrEqual($budget);
    expect(DB::table(HtmlCacheRequestObservationStore::TABLE)->count())
        ->toBe($sampleObservation ? 1 : 0);
})->with([
    'without request observation' => [false, 142],
    'with request observation' => [true, 148],
]);

test('rich blog archive and tag routes stay inside the public query budget', function (string $routeKey, int $budget, bool $sampleObservation, int $observationCount): void {
    $fixture = blogRichRouteQueryBudgetFixture(articleCount: 8);

    $queryCount = blogMeasurePublicRouteQueries($fixture[$routeKey], $sampleObservation);

    expect($queryCount)->toBeLessThanOrEqual($budget);
    expect(DB::table(HtmlCacheRequestObservationStore::TABLE)->count())->toBe($observationCount);
})->with([
    // A sampled index observation adds six deferred queries for URL resolution
    // and request counters. Keep the unsampled budget and cover both outcomes.
    'blog index' => ['blog_url', 110, false, 0],
    'blog index with request observation' => ['blog_url', 116, true, 1],
    // Includes the cache-safe public widget snapshot lookup, port-aware
    // domain resolution, and bounded pre-render footer hydration required by
    // layout-native archive pages. Core's required morph map also lists each
    // model's stored class name, so resolving the public pageable morph types
    // checks every Pageable model's table twice, on each of two lookups: four
    // extra schema queries on these two routes. Lower the budgets again once
    // Core checks each model once.
    // These virtual routes have no persisted URL row for the observation
    // lookup, so sampling adds three reads but does not write an observation.
    'archive month' => ['archive_url', 129, false, 0],
    'archive month with observation sampling' => ['archive_url', 132, true, 0],
    'tag result' => ['tag_url', 141, false, 0],
    'tag result with observation sampling' => ['tag_url', 144, true, 0],
]);

test('Foundation hands prepared values to the Blog request before runtime hydration', function (): void {
    $fixture = blogRichRouteQueryBudgetFixture(articleCount: 3);
    $checked = false;
    Event::listen(FrontendContextResolved::class, function (FrontendContextResolved $event) use (&$checked): void {
        $state = resolve(FrontendState::class);
        $prepared = $event->context->getFrontendData();
        assertIsArray($prepared);
        expect($state->page())->toBe($event->context->page());
        expect($state->site())->toBe($event->context->site());
        expect($state->language())->toBe($event->context->language());
        expect($state->getFrontendData())
            ->toHaveKey('foundation.footer.contact_page', $prepared['foundation.footer.contact_page'])
            ->toHaveKey('foundation.page.ancestors', $prepared['foundation.page.ancestors'])
            ->not->toHaveKey('foundation.page.home');
        $checked = true;
    });

    blogMeasurePublicRouteQueries($fixture['blog_url']);

    expect($checked)->toBeTrue();
})->group('blog-prepared-handoff');

test('Blog preserves prepared null and empty values and hydrates absent values', function (string $mode): void {
    $fixture = blogRichRouteQueryBudgetFixture(articleCount: 3);
    blogMeasurePublicRouteQueries($fixture['blog_url']);
    $state = resolve(FrontendState::class);
    $context = new FrontendContext(
        site: $state->site(),
        language: $state->language(),
        page: $state->page(),
        layout: $state->layout(),
        theme: $state->theme(),
        params: [],
        slug: null,
    );
    $ancestors = $mode === 'empty' ? new EloquentCollection : null;
    if ($mode !== 'absent') {
        $context->setFrontendData('foundation.footer.contact_page', null);
        $context->setFrontendData('foundation.page.ancestors', $ancestors);
    }

    // The direct contributor call represents a fresh render after the fixture request.
    app()->forgetScopedInstances();
    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        resolve(BlogFrontendRuntimeManifestContributor::class)->contribute(
            $context,
            FrontendRuntimeManifestData::forRenderingStrategy(RenderingStrategyEnum::BladeOnly),
        );
        $queries = collect(DB::getQueryLog());
    } finally {
        DB::disableQueryLog();
    }

    expect($context->getFrontendData())->toHaveKey('foundation.footer.contact_page', null)
        ->toHaveKey('foundation.page.ancestors', $ancestors);
    expect($queries->filter(fn (array $query): bool => in_array('contact', $query['bindings'], true)))->toHaveCount($mode === 'absent' ? 1 : 0);
    // Core reads the pages above through their parents; an older Core compares tree numbers.
    expect($queries->filter(fn (array $query): bool => str_contains($query['query'], 'with recursive family') || (str_contains($query['query'], 'between') && str_contains($query['query'], '_lft'))))->toHaveCount($mode === 'absent' ? 1 : 0);
})->with(['null', 'empty', 'absent'])->group('blog-prepared-handoff');

/**
 * @return array{
 *     article_url: string,
 *     blog_url: string,
 *     archive_url: string,
 *     tag_url: string,
 * }
 */
function blogRichRouteQueryBudgetFixture(int $articleCount): array
{
    $blogCreator = resolve(BlogCreator::class);

    $language = Language::factory()->english()->create();
    $site = Site::factory()->recycle($language)->withTranslations()->create(['language_id' => $language->id]);
    SiteDomain::factory()
        ->default()
        ->site($site)
        ->language($language)
        ->create([
            'domain' => 'example.com',
            'path' => null,
            'scheme' => null,
        ]);

    $surface = EnsureBlogPublishingSurfaceAction::run(
        new BlogPublishingSurfaceRequestData(site: $site),
    );
    $surface->blogPage->mergeMeta(['limit' => 6]);
    $surface->blogPage->save();

    $articleType = $blogCreator->createArticlePageType();
    $articleLayout = $blogCreator->createArticleLayout();
    $author = User::factory()->create(['bio' => 'Writes useful publishing notes.']);
    // Tag slugs are unique per site and type, so fixture values must not collide.
    $tags = Tag::factory()
        ->count(3)
        ->translate($language)
        ->type(TagTypeEnum::Page)
        ->site($site)
        ->sequence(fn (Sequence $sequence): array => [
            'name' => [$language->code => 'Budget tag ' . $sequence->index],
            'slug' => [$language->code => 'budget-tag-' . $sequence->index],
        ])
        ->create();

    /** @var EloquentCollection<int, Article> $articles */
    $articles = Article::factory()
        ->count($articleCount)
        ->site($site)
        ->layout($articleLayout)
        ->type($articleType)
        ->withTranslations($site->languages)
        ->state(['created_by' => $author->getKey()])
        ->sequence(fn (Sequence $sequence): array => [
            'name' => 'Budget article ' . $sequence->index,
            'visible_from' => now()->subDays($articleCount - $sequence->index),
        ])
        ->create();

    $articles->each(function (Article $article) use ($tags): void {
        $article->tags()->attach($tags->pluck('id')->all());
        $article
            ->addMedia(__DIR__ . '/../../Fixtures/test-image.jpg')
            ->preservingOriginal()
            ->toMediaCollection(MediaCollectionEnum::Image->value);
    });

    /** @var Article $article */
    $article = $articles->sortByDesc('visible_from')->values()->get(2);
    /** @var Tag $tag */
    $tag = $tags->firstOrFail();
    $publishedAt = $article->visible_from ?? $article->created_at;
    assertInstanceOf(DateTimeInterface::class, $publishedAt);
    $publishedAt = CarbonImmutable::instance($publishedAt);
    $archiveDate = ArchiveMonthData::fromDate($publishedAt);

    return [
        'article_url' => blogTestPageUrl($article->pageUrl)->full_url,
        'blog_url' => blogTestPageUrl($surface->blogPage->pageUrl)->full_url,
        'archive_url' => GenerateArchiveUrlAction::run(
            blogTestPageUrl($surface->archivePage->pageUrl),
            $archiveDate,
        ),
        'tag_url' => $tag->getUrl($surface->tagPage, $language),
    ];
}

function blogMeasurePublicRouteQueries(string $url, bool $sampleObservation = false): int
{
    // Fixture saves queue graph/cache maintenance through Laravel's deferred
    // callback queue. Drain that setup work before measuring the public route.
    defer()->invoke();

    DB::flushQueryLog();
    DB::enableQueryLog();

    // The production sampler uses a lottery; force each outcome only for this
    // request and restore it even when a response assertion fails.
    Lottery::setResultFactory(static fn (): bool => $sampleObservation);

    try {
        get($url)
            ->assertOk()
            ->assertDontSee('frontend-authoring', false)
            ->assertDontSee('data-authoring', false)
            ->assertDontSee('data-editable', false)
            ->assertDontSee('signed-editor-url', false);

        $queryCount = count(DB::getQueryLog());
    } finally {
        DB::disableQueryLog();
        Lottery::determineResultsNormally();
    }

    return $queryCount;
}
