<?php

declare(strict_types=1);

use Capell\Blog\Models\Article;
use Capell\Blog\Support\Creator\BlogCreator;
use Capell\Blog\Support\Loader\BlogLoader;
use Capell\Core\EventSourcing\Actions\RecordPageVersionAction;
use Capell\Core\EventSourcing\Enums\PageVersionSource;
use Capell\Core\Exceptions\PageUrlCollisionException;
use Capell\Core\Models\Language;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Carbon\CarbonImmutable;

use function Pest\Laravel\get;

beforeEach(function (): void {
    $this->english = Language::factory()->english(isDefault: true)->createOne();
    $this->german = Language::factory()->createOne(['name' => 'German', 'code' => 'de', 'default' => false]);
    $this->site = Site::factory()->language($this->english)->withTranslations([$this->english, $this->german])->createOne(['language_id' => $this->english->id]);
    SiteDomain::query()->delete();

    foreach ([[$this->english, null, true], [$this->german, '/de', false]] as [$language, $path, $default]) {
        SiteDomain::factory()->createOne(['site_id' => $this->site->id, 'language_id' => $language->id, 'domain' => 'example.com', 'scheme' => 'https', 'path' => $path, 'default' => $default]);
    }

    $this->blog = resolve(BlogCreator::class)->createBlogPage($this->site->refresh());
});

/** @param  array<string, mixed>  $attributes */
function addressedArticle(string $slug, array $attributes = []): Article
{
    $article = Article::factory()->createOne(['site_id' => Site::query()->sole()->id, 'visible_from' => CarbonImmutable::now()->subDay(), ...$attributes]);

    foreach (Language::query()->whereIn('code', ['en', 'de'])->orderBy('id')->get() as $language) {
        $article->translations()->create(['language_id' => $language->id, 'title' => $slug, 'content' => '<p>Words</p>', 'meta' => ['slug' => $slug . '-' . $language->code]]);
    }

    return $article->refresh();
}

function renameArticle(Article $article, string $slug): void
{
    foreach ($article->translations()->with('language')->get() as $translation) {
        $translation->update(['meta' => [...(array) $translation->meta, 'slug' => $slug . '-' . $translation->language->code]]);
    }

    defer()->invoke();
}

/**
 * A visitor asking for this path: 200 there, or sent on with 301s until the page answers. That an old address needs
 * only one of them is for Core's redirects to make sure, the same for pages.
 */
function visitorGets(string $path, ?string $leadsTo = null): void
{
    $response = get('https://example.com' . $path);

    if ($leadsTo === null) {
        $response->assertOk();

        return;
    }

    for ($hop = 0; $hop < 5 && $response->getStatusCode() === 301; $hop++) {
        $path = (string) parse_url((string) $response->headers->get('Location'), PHP_URL_PATH);
        $response = get('https://example.com' . $path);
    }

    $response->assertOk();
    expect($path)->toBe($leadsTo);
}

it('sends every address a live article ever had to it, in every language', function (): void {
    $article = addressedArticle('first');

    renameArticle($article, 'second');
    renameArticle($article, 'third');

    foreach (['/blog/' => 'en', '/de/blog/' => 'de'] as $blog => $code) {
        visitorGets($blog . 'third-' . $code);
        visitorGets($blog . 'first-' . $code, $blog . 'third-' . $code);
        visitorGets($blog . 'second-' . $code, $blog . 'third-' . $code);
    }
});

it('makes no circle when an address is changed back', function (): void {
    $article = addressedArticle('first');

    renameArticle($article, 'second');
    renameArticle($article, 'first');

    visitorGets('/blog/first-en');
    visitorGets('/blog/second-en', '/blog/first-en');
});

it('keeps no old address of a draft that was never live', function (): void {
    $article = addressedArticle('first', ['visible_from' => CarbonImmutable::now()->addYear()]);
    RecordPageVersionAction::run($article->refresh(), PageVersionSource::Edit);

    renameArticle($article, 'second');

    expect(PageUrl::query()->whereMorphedTo('pageable', $article)->where('language_id', $this->english->id)->pluck('url')->all())
        ->toBe(['/blog/second-en']);
});

it('takes no address that another article uses now, or still forwards', function (string $taken): void {
    $first = addressedArticle('first');
    renameArticle($first, 'second');

    expect(fn (): Article => addressedArticle($taken))->toThrow(PageUrlCollisionException::class);

    visitorGets('/blog/first-en', '/blog/second-en');
    visitorGets('/blog/second-en');
})->with(['the address in use' => 'second', 'an old address' => 'first']);

it('moves the articles with the blog page and sends their old addresses after them', function (): void {
    $article = addressedArticle('first');
    renameArticle($article, 'second');

    // The site has been serving the blog, so its page is in the cache when the address changes.
    config(['capell.disable_cache' => false]);
    BlogLoader::getBlogPageUrl($this->site, $this->english, fullUrl: false);

    $words = $this->blog->translations()->where('language_id', $this->english->id)->firstOrFail();
    $words->update(['meta' => [...(array) $words->meta, 'slug' => 'news']]);
    defer()->invoke();

    visitorGets('/news/second-en');
    visitorGets('/blog/first-en', '/news/second-en');
    visitorGets('/blog/second-en', '/news/second-en');
});
