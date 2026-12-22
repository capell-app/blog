<?php

declare(strict_types=1);

use Capell\Blog\Actions\EnsureBlogPublishingSurfaceAction;
use Capell\Blog\Data\BlogPublishingSurfaceRequestData;
use Capell\Blog\Models\Article;
use Capell\Blog\Support\Creator\BlogCreator;
use Capell\Core\Models\SiteDomain;
use Capell\Frontend\Support\Security\PublicHtmlSafetyInspector;
use Capell\HtmlCache\Support\Cache\HtmlCachePathResolver;
use Capell\HtmlCache\Support\Cache\HtmlCacheStore;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\get;
use function Pest\Laravel\travelTo;

// Bug caught: the Blog index carried the visitor's CSRF token in Livewire's script tag, so the
// shared HTML cache refused to store it. The Archive page never did (it runs no Livewire runtime of
// its own); it stays here so a change that gives it one is caught.
it('stores the blog listing pages in the shared HTML cache without the visitor session token', function (string $path): void {
    Storage::fake('page_cache');
    app()->forgetInstance(HtmlCacheStore::class);
    config()->set('capell-html-cache.enabled', true);
    config()->set('capell-html-cache.write_enabled', true);
    config()->set('capell.disable_cache', false);

    travelTo(CarbonImmutable::parse('2026-06-10 09:00:00'));
    $creator = resolve(BlogCreator::class);
    $domain = SiteDomain::factory()->default()->create(['domain' => 'listing-token.example.test', 'path' => null, 'scheme' => 'https']);
    EnsureBlogPublishingSurfaceAction::run(new BlogPublishingSurfaceRequestData(site: $domain->site));
    Article::factory()
        ->site($domain->site)
        ->layout($creator->createArticleLayout())
        ->type($creator->createArticlePageType())
        ->withTranslations($domain->site->languages)
        ->create(['name' => 'Listed launch post', 'visible_from' => CarbonImmutable::parse('2026-06-01 09:00:00')]);

    $response = get('https://listing-token.example.test' . $path)->assertOk()->assertSeeText('Listed launch post');
    $file = resolve(HtmlCachePathResolver::class)->pathForUrl($path, $domain);

    expect($response->headers->get('X-Frontend-Cache'))->toBe('MISS')
        ->and((string) $response->headers->get('Cache-Control'))->not->toContain('no-store')
        ->and(Storage::disk('page_cache')->exists($file))->toBeTrue();

    $cached = (string) Storage::disk('page_cache')->get($file);

    expect(resolve(PublicHtmlSafetyInspector::class)->containsBakedCsrfToken($cached))->toBeFalse();
})->with([
    'blog index' => ['/blog'],
    'archive' => ['/blog/archives/2026-06'],
]);
