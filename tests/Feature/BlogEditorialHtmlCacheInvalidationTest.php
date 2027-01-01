<?php

declare(strict_types=1);

use Capell\Blog\Actions\EnsureBlogPublishingSurfaceAction;
use Capell\Blog\Actions\GenerateBlogAuthorUrlAction;
use Capell\Blog\Data\BlogAuthorData;
use Capell\Blog\Data\BlogPublishingSurfaceRequestData;
use Capell\Blog\Models\Article;
use Capell\Blog\Support\Creator\BlogCreator;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\HtmlCache\Actions\ResolveCachedUrlsForModelAction;
use Capell\HtmlCache\Support\Cache\HtmlCacheDependencyTracking;
use Capell\HtmlCache\Support\Cache\HtmlCachePathResolver;
use Capell\HtmlCache\Support\Cache\HtmlCacheStore;
use Capell\Tags\Enums\TagTypeEnum;
use Capell\Tags\Models\Tag;
use Capell\Tests\Fixtures\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\get as visit;
use function Pest\Laravel\travelTo;

use Symfony\Component\HttpFoundation\Response;

// Bug caught: with the Blog pages stored, publishing a draft or scheduled article left the index, archive, tag and
// author pages without it, and a 404 stored for the article while it was hidden kept answering after it went live.
// Renaming an author left the old name on every stored page that shows it.
beforeEach(function (): void {
    Storage::fake('page_cache');
    app()->forgetInstance(HtmlCacheStore::class);
    config()->set('capell-html-cache.enabled', true);
    config()->set('capell-html-cache.write_enabled', true);
    config()->set('capell.disable_cache', false);
    config()->set('queue.default', 'sync');
    config()->set('capell-html-cache.invalidation.mode', 'instant');
    // A shared cache serialises what it stores, and every real request starts with an empty in-process cache.
    config()->set('cache.default', 'file');
    config()->set('cache.stores.file.path', storage_path('framework/cache/editorial-' . uniqid()));
    Cache::purge('file');
});

afterEach(function (): void {
    $path = config('cache.stores.file.path');

    if (is_string($path)) {
        File::deleteDirectory($path);
    }
});

/**
 * @return array{domain: SiteDomain, paths: array<string, string>, author: User, authorPageUrl: PageUrl, tag: Tag, creator: BlogCreator}
 */
function blogEditorialSurface(): array
{
    travelTo(CarbonImmutable::parse('2026-06-10 09:00:00'));

    $creator = resolve(BlogCreator::class);
    $domain = SiteDomain::factory()->default()->create(['domain' => 'editorial-blog.example.test', 'path' => null, 'scheme' => 'https']);
    $surface = EnsureBlogPublishingSurfaceAction::run(new BlogPublishingSurfaceRequestData(site: $domain->site));
    $language = $domain->site->languages()->firstOrFail();
    $tag = Tag::factory()->translate($language)->type(TagTypeEnum::Page)->create();
    $author = User::factory()->create(['name' => 'Ada Lovelace', 'email' => 'ada.private@example.test']);

    $listed = blogEditorialArticle($domain, $tag, $author, $creator, 'Listed launch post', CarbonImmutable::parse('2026-06-01 09:00:00'));

    HtmlCacheDependencyTracking::markCurrent();

    return [
        'domain' => $domain,
        'author' => $author,
        'authorPageUrl' => blogTestPageUrl($surface->authorPage->pageUrl),
        'tag' => $tag,
        'creator' => $creator,
        'paths' => [
            'index' => '/blog',
            'archive' => '/blog/archives/2026-06',
            'tag' => (string) parse_url($tag->getUrl($surface->tagPage, $language), PHP_URL_PATH),
            'author' => (string) parse_url(GenerateBlogAuthorUrlAction::run(blogTestPageUrl($surface->authorPage->pageUrl), BlogAuthorData::stableSlugFor((int) $author->getKey(), 'Ada Lovelace')), PHP_URL_PATH),
            'listed article' => blogEditorialPath($listed),
        ],
    ];
}

function blogEditorialArticle(SiteDomain $domain, Tag $tag, User $author, BlogCreator $creator, string $name, mixed $visibleFrom): Article
{
    $article = Article::factory()
        ->site($domain->site)
        ->layout($creator->createArticleLayout())
        ->type($creator->createArticlePageType())
        ->withTranslations($domain->site->languages)
        ->hasAttached($tag)
        ->create(['name' => $name, 'visible_from' => $visibleFrom]);
    $article->forceFill(['created_by' => $author->getKey(), 'author_id' => $author->getKey()])->saveQuietly();

    return $article;
}

function blogEditorialPath(Article $article): string
{
    $url = $article->pageUrl()->value('url');

    throw_unless(is_string($url), RuntimeException::class, 'The article has no address.');

    return $url;
}

/**
 * @return TestResponse<Response>
 */
function blogEditorialGet(string $path): TestResponse
{
    CapellCore::flushLocalCache();

    return visit('https://editorial-blog.example.test' . $path);
}

/**
 * Visit every path, as a visitor would, so each one is stored.
 *
 * @param  array<string, string>  $paths
 */
function blogEditorialWarm(array $paths): void
{
    foreach ($paths as $path) {
        blogEditorialGet($path);
    }
}

it('shows a draft article on every listing and serves its address once it is published', function (string $state): void {
    ['domain' => $domain, 'paths' => $paths, 'author' => $author, 'tag' => $tag, 'creator' => $creator] = blogEditorialSurface();
    $hidden = blogEditorialArticle($domain, $tag, $author, $creator, 'Hidden launch post', $state === 'draft' ? PublishSentinel::draftValue() : CarbonImmutable::parse('2026-07-01 09:00:00'));
    $paths['hidden article'] = blogEditorialPath($hidden);
    blogEditorialWarm($paths);
    blogEditorialWarm(['hidden article' => $paths['hidden article']]);

    // A visitor who followed the address early was told it does not exist, and that answer is stored.
    expect(Storage::disk('page_cache')->exists(resolve(HtmlCachePathResolver::class)->pathForUrl($paths['hidden article'], $domain, error: true)))->toBeTrue();

    $hidden->update(['visible_from' => CarbonImmutable::parse('2026-06-09 09:00:00')]);
    foreach (['index', 'archive', 'tag', 'author'] as $listing) {
        $response = blogEditorialGet($paths[$listing])->assertOk();
        expect((string) $response->getContent())->toContain('Hidden launch post');
    }

    blogEditorialGet($paths['hidden article'])->assertOk()->assertSee('Hidden launch post');
})->with([
    'draft' => ['draft'],
    'scheduled' => ['scheduled'],
]);

it('shows a renamed author on the stored %s page', function (string $page): void {
    ['paths' => $paths, 'author' => $author] = blogEditorialSurface();
    blogEditorialWarm($paths);

    $author->update(['name' => 'Ada King']);

    $content = (string) blogEditorialGet($paths[$page])->getContent();

    expect($content)->not->toContain('Ada Lovelace')
        ->and($content)->toContain('Ada King');
})->with(['index', 'archive', 'tag', 'author']);

it('leaves stored pages alone when an author changes something they do not show', function (): void {
    ['paths' => $paths, 'author' => $author, 'domain' => $domain] = blogEditorialSurface();
    blogEditorialWarm($paths);
    $file = resolve(HtmlCachePathResolver::class)->pathForUrl($paths['index'], $domain);

    $author->forceFill(['remember_token' => 'unrelated'])->save();

    expect(Storage::disk('page_cache')->exists($file))->toBeTrue();
});

it('resolves the address of an article that no cached page records yet', function (): void {
    ['domain' => $domain, 'author' => $author, 'tag' => $tag, 'creator' => $creator] = blogEditorialSurface();
    $article = blogEditorialArticle($domain, $tag, $author, $creator, 'Unrecorded post', CarbonImmutable::parse('2026-07-01 09:00:00'));

    $urls = ResolveCachedUrlsForModelAction::run($article);

    expect($urls->all())->toContain('https://editorial-blog.example.test' . blogEditorialPath($article));
});

it('withdraws the stored article page when it is hidden again or deleted, in either invalidation mode', function (string $mode, string $hideAs): void {
    config()->set('capell-html-cache.invalidation.mode', $mode);
    ['domain' => $domain, 'paths' => $paths] = blogEditorialSurface();
    blogEditorialGet($paths['listed article'])->assertOk();
    $file = resolve(HtmlCachePathResolver::class)->pathForUrl($paths['listed article'], $domain);
    expect(Storage::disk('page_cache')->exists($file))->toBeTrue();

    $article = Article::query()->firstOrFail();

    match ($hideAs) {
        'deleted' => $article->delete(),
        'draft' => $article->update(['visible_from' => PublishSentinel::draftValue()]),
        default => $article->update(['visible_from' => CarbonImmutable::parse('2026-07-01 09:00:00')]),
    };

    expect(Storage::disk('page_cache')->exists($file))->toBeFalse();
})->with([
    'instant draft' => ['instant', 'draft'],
    'instant future date' => ['instant', 'future'],
    'scheduled draft' => ['scheduled', 'draft'],
    'scheduled future date' => ['scheduled', 'future'],
    'instant deletion' => ['instant', 'deleted'],
    'scheduled deletion' => ['scheduled', 'deleted'],
]);

it('shows a public article on the archive of the month it is moved to', function (): void {
    ['paths' => $paths] = blogEditorialSurface();
    blogEditorialWarm($paths);
    blogEditorialGet('/blog/archives/2026-05');

    Article::query()->firstOrFail()->update(['visible_from' => CarbonImmutable::parse('2026-05-15 09:00:00')]);

    expect((string) blogEditorialGet('/blog/archives/2026-05')->getContent())->toContain('Listed launch post')
        ->and((string) blogEditorialGet($paths['archive'])->getContent())->not->toContain('Listed launch post');
});

it('moves a public article to its new author page when the author changes', function (): void {
    ['paths' => $paths, 'authorPageUrl' => $authorPageUrl] = blogEditorialSurface();
    $grace = User::factory()->create(['name' => 'Grace Hopper']);
    $gracePath = (string) parse_url(GenerateBlogAuthorUrlAction::run($authorPageUrl, BlogAuthorData::stableSlugFor((int) $grace->getKey(), 'Grace Hopper')), PHP_URL_PATH);
    blogEditorialWarm($paths);

    Article::query()->firstOrFail()->update(['author_id' => $grace->getKey()]);

    expect(blogEditorialGet($paths['author'])->getStatusCode())->toBe(404)
        ->and((string) blogEditorialGet($gracePath)->getContent())->toContain('Listed launch post');
});
