<?php

declare(strict_types=1);

use Capell\Blog\Actions\EnsureBlogPublishingSurfaceAction;
use Capell\Blog\Actions\GenerateBlogAuthorUrlAction;
use Capell\Blog\Data\BlogPublishingSurfaceRequestData;
use Capell\Blog\Enums\CacheEnum;
use Capell\Blog\Models\Article;
use Capell\Blog\Support\Creator\BlogCreator;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\Frontend\Enums\CacheEnum as FrontendCacheEnum;
use Capell\Tags\Enums\TagTypeEnum;
use Capell\Tags\Models\Tag;
use Capell\Tests\Fixtures\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\get;
use function Pest\Laravel\travelTo;

// The listing, archive, tag and author pages read their article ids from Core's listing cache. Editing an
// article's dates changes which articles are listed without touching a translation, so only the Blog's own
// invalidation can refresh that cache. The HTML cache is off so the data layer is what is under test.
beforeEach(function (): void {
    config()->set('capell-html-cache.enabled', false);
    config()->set('capell.disable_cache', false);
    travelTo(CarbonImmutable::parse('2026-06-10 09:00:00'));
});

/** @return array{host: string, paths: array<string, string>, make: Closure(string, CarbonImmutable|string): Article} */
function blogListingCacheSurface(): array
{
    $creator = resolve(BlogCreator::class);
    $domain = SiteDomain::factory()->default()->create(['domain' => 'listing-cache.example.test', 'path' => null, 'scheme' => 'https']);
    $surface = EnsureBlogPublishingSurfaceAction::run(new BlogPublishingSurfaceRequestData(site: $domain->site));
    $language = $domain->site->languages()->firstOrFail();
    $tag = Tag::factory()->translate($language)->type(TagTypeEnum::Page)->create();
    $author = User::factory()->create(['name' => 'Ada Lovelace', 'email' => 'ada.private@example.test']);

    $make = function (string $title, CarbonImmutable|string $visibleFrom) use ($domain, $creator, $tag, $author): Article {
        $article = Article::factory()
            ->site($domain->site)
            ->layout($creator->createArticleLayout())
            ->type($creator->createArticlePageType())
            ->withTranslations($domain->site->languages, ['title' => $title])
            ->hasAttached($tag)
            ->create(['name' => $title, 'visible_from' => $visibleFrom]);
        $article->forceFill(['created_by' => $author->getKey(), 'author_id' => $author->getKey()])->saveQuietly();

        return $article->refresh();
    };

    return [
        'host' => 'https://listing-cache.example.test',
        'paths' => [
            'blog index' => '/blog',
            'archive' => '/blog/archives/2026-06',
            'tag' => (string) parse_url($tag->getUrl($surface->tagPage, $language), PHP_URL_PATH),
            'author' => (string) parse_url(GenerateBlogAuthorUrlAction::run(blogTestPageUrl($surface->authorPage->pageUrl), 'ada-lovelace'), PHP_URL_PATH),
        ],
        'make' => $make,
    ];
}

/**
 * The names of the pages whose answer to the next request does not match the expectation.
 *
 * @param  array<string, string>  $paths
 * @return list<string>
 */
function blogListingPagesWhere(string $host, array $paths, string $title, bool $listed): array
{
    return array_keys(array_filter(
        $paths,
        fn (string $path): bool => str_contains((string) get($host . $path)->getContent(), $title) !== $listed,
    ));
}

/** @param array<string, string> $paths */
function warmBlogListingPages(string $host, array $paths): void
{
    foreach ($paths as $path) {
        get($host . $path)->assertOk();
    }
}

it('lists a scheduled article on every listing once its date is edited to now', function (): void {
    ['host' => $host, 'paths' => $paths, 'make' => $make] = blogListingCacheSurface();
    $make('Already listed post', CarbonImmutable::parse('2026-06-01 09:00:00'));
    $scheduled = $make('Scheduled by date edit', CarbonImmutable::parse('2026-07-01 09:00:00'));
    warmBlogListingPages($host, $paths);

    $scheduled->update(['visible_from' => CarbonImmutable::parse('2026-06-08 09:00:00')]);

    expect(blogListingPagesWhere($host, $paths, 'Scheduled by date edit', listed: true))->toBe([]);
});

it('lists a draft on every listing once it is published', function (): void {
    ['host' => $host, 'paths' => $paths, 'make' => $make] = blogListingCacheSurface();
    $make('Already listed post', CarbonImmutable::parse('2026-06-01 09:00:00'));
    $draft = $make('Draft made public', PublishSentinel::draftValue());
    warmBlogListingPages($host, $paths);

    $draft->update(['visible_from' => CarbonImmutable::now()]);

    expect(blogListingPagesWhere($host, $paths, 'Draft made public', listed: true))->toBe([]);
});

it('drops an article from every listing once its end date passes', function (): void {
    ['host' => $host, 'paths' => $paths, 'make' => $make] = blogListingCacheSurface();
    $make('Keeps its place', CarbonImmutable::parse('2026-06-01 09:00:00'));
    $ending = $make('Ends by date edit', CarbonImmutable::parse('2026-06-02 09:00:00'));
    warmBlogListingPages($host, $paths);

    $ending->update(['visible_until' => CarbonImmutable::parse('2026-06-09 09:00:00')]);

    expect(blogListingPagesWhere($host, $paths, 'Ends by date edit', listed: false))->toBe([]);
});

it('rebuilds the listings only once the article edit commits', function (): void {
    ['make' => $make] = blogListingCacheSurface();
    $scheduled = $make('Scheduled inside a transaction', CarbonImmutable::parse('2026-07-01 09:00:00'));
    $site = Site::query()->findOrFail($scheduled->site_id);
    $languageId = $site->languages()->firstOrFail()->id;
    $generationKey = FrontendCacheEnum::listingGeneration($site->id, $languageId);
    $tagsVersionKey = CacheEnum::siteTagsVersion($site->id, $languageId);
    $before = [CapellCore::getFromCache($generationKey), Cache::store()->get($tagsVersionKey)];

    // A request served before the commit would otherwise rebuild the listings from the old dates under the new
    // counter, and keep them until the next edit.
    DB::transaction(function () use ($scheduled, $generationKey, $tagsVersionKey, $before): void {
        $scheduled->update(['visible_from' => CarbonImmutable::parse('2026-06-08 09:00:00')]);

        expect([CapellCore::getFromCache($generationKey), Cache::store()->get($tagsVersionKey)])->toBe($before);
    });

    expect(CapellCore::getFromCache($generationKey))->not->toBe($before[0])
        ->and(Cache::store()->get($tagsVersionKey))->not->toBe($before[1]);
});
