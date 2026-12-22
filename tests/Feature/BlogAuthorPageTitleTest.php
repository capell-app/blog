<?php

declare(strict_types=1);

use Capell\Blog\Actions\EnsureBlogPublishingSurfaceAction;
use Capell\Blog\Actions\GenerateBlogAuthorUrlAction;
use Capell\Blog\Data\BlogAuthorData;
use Capell\Blog\Data\BlogPublishingSurfaceRequestData;
use Capell\Blog\Models\Article;
use Capell\Blog\Support\Creator\BlogCreator;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\SiteDomain;
use Capell\HtmlCache\Support\Cache\HtmlCacheDependencyTracking;
use Capell\HtmlCache\Support\Cache\HtmlCacheStore;
use Capell\Tags\Enums\TagTypeEnum;
use Capell\Tags\Models\Tag;
use Capell\Tests\Fixtures\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\get;
use function Pest\Laravel\travelTo;

// Guard: the author page's title carries the author's name, so one author's page must never show another's, with the
// HTML cache on or off. The test process keeps an in-process cache across requests that a real request does not, so
// it is emptied before each one.
beforeEach(function (): void {
    Storage::fake('page_cache');
    app()->forgetInstance(HtmlCacheStore::class);
    config()->set('capell-html-cache.write_enabled', true);
    config()->set('capell.disable_cache', false);
    config()->set('queue.default', 'sync');
    // A shared cache serialises what it stores; the array store keeps the very object unless told to serialise.
    config()->set('cache.default', 'file');
    config()->set('cache.stores.file.path', storage_path('framework/cache/author-title-' . uniqid()));
    Cache::purge('file');
});

afterEach(function (): void {
    $path = config('cache.stores.file.path');

    if (is_string($path)) {
        File::deleteDirectory($path);
    }
});

it('titles each author page with its own author', function (bool $htmlCache): void {
    config()->set('capell-html-cache.enabled', $htmlCache);
    travelTo(CarbonImmutable::parse('2026-06-10 09:00:00'));

    $creator = resolve(BlogCreator::class);
    $domain = SiteDomain::factory()->default()->create(['domain' => 'authors-blog.example.test', 'path' => null, 'scheme' => 'https']);
    $surface = EnsureBlogPublishingSurfaceAction::run(new BlogPublishingSurfaceRequestData(site: $domain->site));
    $language = $domain->site->languages()->firstOrFail();
    $tag = Tag::factory()->translate($language)->type(TagTypeEnum::Page)->create();
    $paths = [];

    foreach (['Ada Lovelace', 'Grace Hopper'] as $name) {
        $author = User::factory()->create(['name' => $name]);
        $article = Article::factory()
            ->site($domain->site)
            ->layout($creator->createArticleLayout())
            ->type($creator->createArticlePageType())
            ->withTranslations($domain->site->languages)
            ->hasAttached($tag)
            ->create(['name' => 'Post by ' . $name, 'visible_from' => CarbonImmutable::parse('2026-06-01 09:00:00')]);
        $article->forceFill(['created_by' => $author->getKey(), 'author_id' => $author->getKey()])->saveQuietly();
        $paths[$name] = (string) parse_url(GenerateBlogAuthorUrlAction::run(blogTestPageUrl($surface->authorPage->pageUrl), BlogAuthorData::stableSlugFor((int) $author->getKey(), $name)), PHP_URL_PATH);
    }

    HtmlCacheDependencyTracking::markCurrent();
    // Each page twice, so a stored or cached copy is the one served the second time.
    $titles = [];

    foreach ([...array_keys($paths), ...array_keys($paths)] as $name) {
        // A real request starts with an empty in-process cache; the test process keeps one across requests.
        CapellCore::flushLocalCache();
        $content = (string) get('https://authors-blog.example.test' . $paths[$name])->getContent();
        $titles[] = $name . ' => ' . (preg_match('/Articles by ([A-Za-z ]+?) \|/', $content, $m) === 1 ? $m[1] : 'no title');
    }

    expect($titles)->toBe(['Ada Lovelace => Ada Lovelace', 'Grace Hopper => Grace Hopper', 'Ada Lovelace => Ada Lovelace', 'Grace Hopper => Grace Hopper']);
})->with(['html cache on' => true, 'html cache off' => false]);
