<?php

declare(strict_types=1);

use Capell\Blog\Actions\ClearArticleTagChangeCacheAction;
use Capell\Blog\Actions\EnsureBlogPublishingSurfaceAction;
use Capell\Blog\Actions\UpdateArticleTagsAction;
use Capell\Blog\Data\BlogPublishingSurfaceRequestData;
use Capell\Blog\Enums\CacheEnum;
use Capell\Blog\Models\Article;
use Capell\Blog\Support\Creator\BlogCreator;
use Capell\Core\Events\FrontendSurrogateKeysInvalidated;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\HtmlCache\Support\Cache\HtmlCacheDependencyTracking;
use Capell\HtmlCache\Support\Cache\HtmlCachePathResolver;
use Capell\HtmlCache\Support\Cache\HtmlCacheStore;
use Capell\Tags\Actions\MergeTagsAction;
use Capell\Tags\Actions\PreviewTagMergeAction;
use Capell\Tags\Enums\TagTypeEnum;
use Capell\Tags\Models\Tag;
use Capell\Tests\Fixtures\Models\User;
use Carbon\CarbonImmutable;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\get;
use function Pest\Laravel\travelTo;

use Symfony\Component\Finder\SplFileInfo;

// Bug caught: adding or removing a tag changes no column on the article, so no model event fired. The tag pages kept
// their old article list until the cache expired, with the stored pages on and with them off.
beforeEach(function (): void {
    Storage::fake('page_cache');
    app()->forgetInstance(HtmlCacheStore::class);
    config()->set('capell-html-cache.write_enabled', true);
    config()->set('capell.disable_cache', false);
    config()->set('queue.default', 'sync');
    config()->set('capell-html-cache.invalidation.mode', 'instant');
    // A shared cache serialises what it stores, and every real request starts with an empty in-process cache.
    config()->set('cache.default', 'file');
    config()->set('cache.stores.file.path', storage_path('framework/cache/tag-change-' . uniqid()));
    Cache::purge('file');
    travelTo(CarbonImmutable::parse('2026-06-10 09:00:00'));
});

afterEach(function (): void {
    $path = config('cache.stores.file.path');

    if (is_string($path)) {
        File::deleteDirectory($path);
    }
});

/** @return array{article: Article, kept: Tag, other: Tag, paths: array<string, string>} */
function blogTagChangeSurface(): array
{
    $creator = resolve(BlogCreator::class);
    $domain = SiteDomain::factory()->default()->create(['domain' => 'tag-change.example.test', 'path' => null, 'scheme' => 'https']);
    $surface = EnsureBlogPublishingSurfaceAction::run(new BlogPublishingSurfaceRequestData(site: $domain->site));
    $language = $domain->site->languages()->firstOrFail();
    $kept = Tag::factory()->translate($language)->type(TagTypeEnum::Page)->create();
    $other = Tag::factory()->translate($language)->type(TagTypeEnum::Page)->create();

    $article = Article::factory()
        ->site($domain->site)
        ->layout($creator->createArticleLayout())
        ->type($creator->createArticlePageType())
        ->withTranslations($domain->site->languages, ['title' => 'Retagged launch post'])
        ->hasAttached($kept)
        ->create(['name' => 'Retagged launch post', 'visible_from' => CarbonImmutable::parse('2026-06-01 09:00:00')]);
    // A second article carries both tags, so each tag page stays public whichever tags the first one has.
    Article::factory()
        ->site($domain->site)
        ->layout($creator->createArticleLayout())
        ->type($creator->createArticlePageType())
        ->withTranslations($domain->site->languages, ['title' => 'Unrelated post'])
        ->hasAttached([$kept, $other])
        ->create(['name' => 'Unrelated post', 'visible_from' => CarbonImmutable::parse('2026-06-02 09:00:00')]);

    HtmlCacheDependencyTracking::markCurrent();

    return [
        'article' => $article->refresh(),
        'kept' => $kept,
        'other' => $other,
        'paths' => [
            'kept tag' => (string) parse_url($kept->getUrl($surface->tagPage, $language), PHP_URL_PATH),
            'other tag' => (string) parse_url($other->getUrl($surface->tagPage, $language), PHP_URL_PATH),
        ],
    ];
}

function blogTagChangePage(string $path): string
{
    CapellCore::flushLocalCache();

    return (string) get('https://tag-change.example.test' . $path)->assertOk()->getContent();
}

/** The text of the tag page's own article list, without the latest-articles widgets every Blog page shows. */
function blogTagChangeTagResults(string $path): string
{
    $results = HTMLDocument::createFromString(blogTagChangePage($path), LIBXML_NOERROR)->querySelector('section.widget-page-slot');

    throw_unless($results instanceof Element, RuntimeException::class, 'The tag page has no article list.');

    return (string) $results->textContent;
}

/**
 * Visit every page as a visitor would, so each one is stored when stored pages are on, and check where the article
 * starts: on the kept tag's page and not on the other tag's page.
 *
 * @param  array<string, string>  $paths
 */
function blogTagChangeWarm(array $paths, bool $storedPages): void
{
    foreach ($paths as $path) {
        blogTagChangePage($path);
    }

    $domain = SiteDomain::query()->where('domain', 'tag-change.example.test')->firstOrFail();
    $stored = Storage::disk('page_cache')->exists(resolve(HtmlCachePathResolver::class)->pathForUrl($paths['kept tag'], $domain));

    expect($stored)->toBe($storedPages)
        ->and(blogTagChangeTagResults($paths['kept tag']))->toContain('Retagged launch post', 'Unrelated post')
        ->and(blogTagChangeTagResults($paths['other tag']))->toContain('Unrelated post')->not->toContain('Retagged launch post');
}

dataset('stored pages', [
    'stored pages on' => [true],
    'stored pages off' => [false],
]);

it('drops the article from a tag page once the bulk action removes the tag', function (bool $storedPages): void {
    config()->set('capell-html-cache.enabled', $storedPages);
    ['article' => $article, 'kept' => $kept, 'paths' => $paths] = blogTagChangeSurface();
    blogTagChangeWarm($paths, $storedPages);

    UpdateArticleTagsAction::run([$article], [$kept->getKey()], UpdateArticleTagsAction::REMOVE);

    expect(blogTagChangeTagResults($paths['kept tag']))->not->toContain('Retagged launch post');
})->with('stored pages');

it('lists the article on a tag page once the bulk action adds the tag', function (bool $storedPages): void {
    config()->set('capell-html-cache.enabled', $storedPages);
    ['article' => $article, 'other' => $other, 'paths' => $paths] = blogTagChangeSurface();
    blogTagChangeWarm($paths, $storedPages);

    UpdateArticleTagsAction::run([$article], [$other->getKey()], UpdateArticleTagsAction::ADD);

    expect(blogTagChangeTagResults($paths['other tag']))->toContain('Retagged launch post');
})->with('stored pages');

it('moves the article between tag pages once its tags are synced, as the article form does on save', function (bool $storedPages): void {
    config()->set('capell-html-cache.enabled', $storedPages);
    ['article' => $article, 'other' => $other, 'paths' => $paths] = blogTagChangeSurface();
    blogTagChangeWarm($paths, $storedPages);

    // The article form's tag field saves after the article itself, through the same call.
    $article->syncTagsWithType([$other->getTranslation('name', 'en')], TagTypeEnum::Page->value);

    expect(blogTagChangeTagResults($paths['kept tag']))->not->toContain('Retagged launch post')
        ->and(blogTagChangeTagResults($paths['other tag']))->toContain('Retagged launch post');
})->with('stored pages');

it('moves the article between tag pages once its tags are synced without a type', function (bool $storedPages): void {
    config()->set('capell-html-cache.enabled', $storedPages);
    ['article' => $article, 'other' => $other, 'paths' => $paths] = blogTagChangeSurface();
    blogTagChangeWarm($paths, $storedPages);

    // An untyped sync replaces every tag the article has, whatever its type.
    $article->syncTags([$other]);

    expect(blogTagChangeTagResults($paths['kept tag']))->not->toContain('Retagged launch post')
        ->and(blogTagChangeTagResults($paths['other tag']))->toContain('Retagged launch post');
})->with('stored pages');

it('moves the article to the kept tag page once its tag is merged into another', function (bool $storedPages): void {
    config()->set('capell-html-cache.enabled', $storedPages);
    ['kept' => $kept, 'other' => $other, 'paths' => $paths] = blogTagChangeSurface();
    blogTagChangeWarm($paths, $storedPages);
    $actor = User::factory()->create();
    Gate::before(static fn (): bool => true);

    // Merging rewrites the tag assignments in bulk, so no article or pivot model event fires for the moved articles.
    $fingerprint = (new PreviewTagMergeAction)->handle($other, [$kept], $actor)->fingerprint;
    MergeTagsAction::run($other, collect([$kept]), $actor, $fingerprint);

    CapellCore::flushLocalCache();
    get('https://tag-change.example.test' . $paths['kept tag'])->assertStatus(301);
    expect(blogTagChangeTagResults($paths['other tag']))->toContain('Retagged launch post', 'Unrelated post');
})->with('stored pages');

it('clears the stored pages only once the tag merge commits', function (): void {
    config()->set('capell-html-cache.enabled', true);
    ['kept' => $kept, 'other' => $other, 'article' => $article] = blogTagChangeSurface();
    $actor = User::factory()->create();
    Gate::before(static fn (): bool => true);
    $fingerprint = (new PreviewTagMergeAction)->handle($other, [$kept], $actor)->fingerprint;
    Event::fake([FrontendSurrogateKeysInvalidated::class]);

    DB::transaction(function () use ($other, $kept, $actor, $fingerprint): void {
        MergeTagsAction::run($other, collect([$kept]), $actor, $fingerprint);

        Event::assertNotDispatched(FrontendSurrogateKeysInvalidated::class);
    });

    Event::assertDispatched(
        FrontendSurrogateKeysInvalidated::class,
        fn (FrontendSurrogateKeysInvalidated $event): bool => $event->surrogateKeys === [sprintf('site-%d', $article->site_id)],
    );
});

it('clears each site once however many of its articles change together', function (): void {
    ['article' => $article] = blogTagChangeSurface();
    $second = Article::query()->whereKeyNot($article->getKey())->where('site_id', $article->site_id)->firstOrFail();
    $site = Site::query()->findOrFail($article->site_id);
    $versionKey = CacheEnum::siteTagsVersion($site->id, $site->languages()->firstOrFail()->id);
    Cache::store()->forget($versionKey);

    // A merge or bulk action can move thousands of articles: the site-wide clears must not repeat for each one.
    ClearArticleTagChangeCacheAction::run([$article, $second]);

    expect(Cache::store()->get($versionKey))->toBe(1);
});

it('leaves the stored pages alone when a save or bulk action does not change the tags', function (): void {
    config()->set('capell-html-cache.enabled', true);
    ['article' => $article, 'kept' => $kept, 'other' => $other] = blogTagChangeSurface();
    Event::fake([FrontendSurrogateKeysInvalidated::class]);

    // The article form saves its tag field on every save, usually with the tags it already has.
    $article->syncTagsWithType([$kept->getTranslation('name', 'en')], TagTypeEnum::Page->value);
    $added = UpdateArticleTagsAction::run([$article], [$kept->getKey()], UpdateArticleTagsAction::ADD);
    $removed = UpdateArticleTagsAction::run([$article], [$other->getKey()], UpdateArticleTagsAction::REMOVE);

    Event::assertNotDispatched(FrontendSurrogateKeysInvalidated::class);
    expect([$added, $removed])->toBe([1, 1]);

    UpdateArticleTagsAction::run([$article], [$other->getKey()], UpdateArticleTagsAction::ADD);

    Event::assertDispatched(
        FrontendSurrogateKeysInvalidated::class,
        fn (FrontendSurrogateKeysInvalidated $event): bool => $event->surrogateKeys === [sprintf('site-%d', $article->site_id)],
    );
});

it('clears the stored pages only once the tag change commits', function (): void {
    config()->set('capell-html-cache.enabled', true);
    ['article' => $article, 'other' => $other] = blogTagChangeSurface();
    Event::fake([FrontendSurrogateKeysInvalidated::class]);

    // A request served before the commit would otherwise rebuild the caches from the old tags.
    DB::transaction(function () use ($article, $other): void {
        UpdateArticleTagsAction::run([$article], [$other->getKey()], UpdateArticleTagsAction::ADD);

        Event::assertNotDispatched(FrontendSurrogateKeysInvalidated::class);
    });

    Event::assertDispatchedTimes(FrontendSurrogateKeysInvalidated::class, 1);
});

it('clears nothing when the tag change rolls back', function (): void {
    config()->set('capell-html-cache.enabled', true);
    ['article' => $article, 'other' => $other] = blogTagChangeSurface();
    Event::fake([FrontendSurrogateKeysInvalidated::class]);

    try {
        DB::transaction(function () use ($article, $other): void {
            UpdateArticleTagsAction::run([$article], [$other->getKey()], UpdateArticleTagsAction::ADD);

            throw new RuntimeException('Roll the tag change back.');
        });
    } catch (RuntimeException) {
    }

    Event::assertNotDispatched(FrontendSurrogateKeysInvalidated::class);
    expect($article->tags()->pluck('tags.id')->all())->not->toContain($other->getKey());
});

it('clears the tag change caches wherever the Blog writes article tags', function (): void {
    // A new place that attaches or detaches tags without this clear brings the stale tag pages back.
    $writers = collect(File::allFiles(dirname(__DIR__, 2) . '/src'))
        ->filter(fn (SplFileInfo $file): bool => preg_match('/tags\(\)->(attach|detach|sync|syncWithoutDetaching|toggle)\(|syncTagIds\(/', (string) file_get_contents($file->getPathname())) === 1)
        ->keyBy(fn (SplFileInfo $file): string => $file->getRelativePathname());
    $unguarded = $writers
        ->reject(fn (SplFileInfo $file): bool => str_contains((string) file_get_contents($file->getPathname()), 'ClearArticleTagChangeCacheAction::run('))
        ->keys()
        ->all();

    // A pattern that matches nothing would pass with no file checked, so the known writers must be found.
    expect($writers->keys()->all())->toContain('Models/Article.php', 'Actions/UpdateArticleTagsAction.php')
        ->and($unguarded)->toBe([]);
});
