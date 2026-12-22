<?php

declare(strict_types=1);

use Capell\Blog\Actions\EnsureBlogPublishingSurfaceAction;
use Capell\Blog\Actions\GenerateBlogAuthorUrlAction;
use Capell\Blog\Data\BlogPublishingSurfaceRequestData;
use Capell\Blog\Models\Article;
use Capell\Blog\Support\Creator\BlogCreator;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\PackageRegistry\CapellPackageRegistry;
use Capell\Frontend\Support\Render\RenderHookRegistry;
use Capell\Frontend\Support\Security\PublicHtmlSafetyInspector;
use Capell\HtmlCache\Support\Cache\HtmlCachePathResolver;
use Capell\HtmlCache\Support\Cache\HtmlCacheStore;
use Capell\Tags\Enums\TagTypeEnum;
use Capell\Tags\Models\Tag;
use Capell\Tests\Fixtures\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\travelTo;

// Bug caught: the Blog manifest declared its output not cacheable, so the Blog index, archive, tag, author and
// article pages were all sent no-store and never stored, although none of them renders anything per visitor.
// These tests run the manifest as shipped (no override) so the declaration itself is what is tested.
beforeEach(function (): void {
    Storage::fake('page_cache');
    app()->forgetInstance(HtmlCacheStore::class);
    config()->set('capell-html-cache.enabled', true);
    config()->set('capell-html-cache.write_enabled', true);
    config()->set('capell.disable_cache', false);
});

/**
 * @return array{domain: SiteDomain, paths: array<string, string>}
 */
function blogCacheabilitySurface(): array
{
    travelTo(CarbonImmutable::parse('2026-06-10 09:00:00'));

    $creator = resolve(BlogCreator::class);
    $domain = SiteDomain::factory()->default()->create(['domain' => 'cacheable-blog.example.test', 'path' => null, 'scheme' => 'https']);
    $surface = EnsureBlogPublishingSurfaceAction::run(new BlogPublishingSurfaceRequestData(site: $domain->site));
    $language = $domain->site->languages()->firstOrFail();

    $tag = Tag::factory()->translate($language)->type(TagTypeEnum::Page)->create();
    $author = User::factory()->create(['name' => 'Ada Lovelace', 'email' => 'ada.private@example.test']);

    $article = Article::factory()
        ->site($domain->site)
        ->layout($creator->createArticleLayout())
        ->type($creator->createArticlePageType())
        ->withTranslations($domain->site->languages)
        ->hasAttached($tag)
        ->create(['name' => 'Listed launch post', 'visible_from' => CarbonImmutable::parse('2026-06-01 09:00:00')]);
    $article->forceFill(['created_by' => $author->getKey(), 'author_id' => $author->getKey()])->saveQuietly();

    $paths = [
        'blog index' => '/blog',
        'archive' => '/blog/archives/2026-06',
        'tag' => (string) parse_url($tag->getUrl($surface->tagPage, $language), PHP_URL_PATH),
        'author' => (string) parse_url(GenerateBlogAuthorUrlAction::run(blogTestPageUrl($surface->authorPage->pageUrl), 'ada-lovelace'), PHP_URL_PATH),
        'article' => (string) $article->pageUrl()->value('url'),
    ];

    return ['domain' => $domain, 'paths' => $paths];
}

it('declares the Blog manifest cacheable', function (): void {
    $manifest = resolve(CapellPackageRegistry::class)->get('capell-app/blog');

    expect($manifest)->not->toBeNull()
        ->and($manifest?->performance->cacheSafety->cacheable)->toBeTrue()
        ->and($manifest?->performance->cacheSafety->sensitiveOutput)->toBeFalse();
});

it('stores each public Blog page in the shared HTML cache with nothing that belongs to one visitor', function (string $page): void {
    ['domain' => $domain, 'paths' => $paths] = blogCacheabilitySurface();
    $path = $paths[$page];
    $file = resolve(HtmlCachePathResolver::class)->pathForUrl($path, $domain);

    // An anonymous visitor renders the page that the cache then stores for everyone.
    $first = get('https://cacheable-blog.example.test' . $path)->assertOk();

    expect($first->headers->get('X-Frontend-Cache'))->toBe('MISS')
        ->and((string) $first->headers->get('Cache-Control'))->not->toContain('no-store')
        ->and(Storage::disk('page_cache')->exists($file))->toBeTrue();

    $cached = (string) Storage::disk('page_cache')->get($file);

    expect($cached)->not->toMatch('/<meta\b[^>]*name="csrf-token"[^>]*content="[^"]+"/')
        ->and($cached)->not->toContain('ada.private@example.test')
        ->and(resolve(PublicHtmlSafetyInspector::class)->containsBakedCsrfToken($cached))->toBeFalse();

    // A signed-in visitor with a live session is handed the same stored copy, with none of their own details in it.
    $visitor = User::factory()->create(['name' => 'Visitor Vera', 'email' => 'vera.private@example.test']);
    actingAs($visitor);
    session()->start();
    session()->regenerateToken();

    $visitorToken = csrf_token();

    $second = get('https://cacheable-blog.example.test' . $path)->assertOk();

    expect($visitorToken)->not->toBe('')
        ->and($second->headers->get('X-Frontend-Cache'))->toBe('HIT')
        ->and($second->getContent())->toBe($cached)
        ->and($second->getContent())->not->toContain($visitorToken)
        ->and($second->getContent())->not->toContain('Visitor Vera')
        ->and($second->getContent())->not->toContain('vera.private@example.test');
})->with([
    'blog index',
    'archive',
    'tag',
    'author',
    'article',
]);

// Blog listings paginate in the path (/blog/2). The one query key they read, pageQuery, is not on the cache's
// allow-list, so a request carrying it is rendered fresh and never stored under the plain listing's key.
it('keeps a query-string request for a Blog listing out of the stored copy of the plain listing', function (): void {
    ['domain' => $domain, 'paths' => $paths] = blogCacheabilitySurface();
    $file = resolve(HtmlCachePathResolver::class)->pathForUrl($paths['blog index'], $domain);

    get('https://cacheable-blog.example.test/blog?pageQuery=2&utm_source=newsletter')->assertOk();

    expect(Storage::disk('page_cache')->exists($file))->toBeFalse();

    get('https://cacheable-blog.example.test/blog')->assertOk();

    expect(Storage::disk('page_cache')->exists($file))->toBeTrue();

    $queried = get('https://cacheable-blog.example.test/blog?pageQuery=2&utm_source=newsletter')->assertOk();

    expect($queried->headers->get('X-Frontend-Cache'))->not->toBe('HIT');
});

// Bug caught: the article meta and after-title hooks were registered cacheSafe: false. That keeps a page out of
// the cache as soon as either renders output, but an empty render counts as cacheable, so the fixtures above (whose
// layouts render both hooks empty) could not show it. Read the registrations themselves.
it('registers every Blog render hook as cache-safe', function (): void {
    blogCacheabilitySurface();
    // Blog registers its hooks when the first public page boots.
    get('https://cacheable-blog.example.test/blog')->assertOk();

    $registered = [];

    foreach (resolve(RenderHookRegistry::class)->contributions() as $hooks) {
        foreach ($hooks as $hook) {
            if ($hook['owner'] === 'capell-app/blog') {
                $registered[(string) $hook['key']] = $hook['cacheSafe'];
            }
        }
    }

    expect(array_keys($registered))->toContain('article-meta', 'after-title', 'footer-tags', 'footer-pages')
        ->and(array_keys(array_filter($registered, fn (bool $cacheSafe): bool => ! $cacheSafe)))->toBe([]);
});
