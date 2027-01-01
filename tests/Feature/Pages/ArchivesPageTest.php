<?php

declare(strict_types=1);

use Capell\Blog\Actions\EnsureArticlePublishingDefaultsAction;
use Capell\Blog\Actions\GenerateArchiveUrlAction;
use Capell\Blog\Bridges\SiteDiscovery\ArchivesSitemap;
use Capell\Blog\Data\ArchiveLinkData;
use Capell\Blog\Data\ArchiveMonthData;
use Capell\Blog\Enums\BlogTypeGroupEnum;
use Capell\Blog\Models\Article;
use Capell\Blog\Support\Creator\BlogCreator;
use Capell\Blog\Support\PageArchiveService;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\SiteDomain;
use Capell\SiteDiscovery\Data\SitemapPageData;
use Capell\Tests\Support\Concerns\TestingFrontend;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Pagination\LengthAwarePaginator;

use function Pest\Laravel\get;

use Sinnbeck\DomAssertions\Asserts\AssertElement;
use Sinnbeck\DomAssertions\Asserts\BaseAssert;

uses(TestingFrontend::class);

test('archive service groups and orders article months portably', function (): void {
    $blogCreator = resolve(BlogCreator::class);
    $siteDomain = SiteDomain::factory()->default()->create();
    $site = $siteDomain->site;
    $articleType = $blogCreator->createArticlePageType();
    $articleLayout = $blogCreator->createArticleLayout();
    $articleType->forceFill([
        'meta' => [
            ...($articleType->meta ?? []),
            'hidden' => false,
        ],
    ])->saveQuietly();

    Article::factory()
        ->site($site)
        ->layout($articleLayout)
        ->state(['blueprint_id' => $articleType->getKey()])
        ->withTranslations($site->languages)
        ->forEachSequence(
            ['name' => 'Archive boundary article 1', 'visible_from' => '2023-01-01'],
            ['name' => 'Archive boundary article 2', 'visible_from' => '2023-03-01'],
            ['name' => 'Archive boundary article 3', 'visible_from' => '2023-02-01'],
            ['name' => 'Archive boundary article 4', 'visible_from' => '2023-03-15'],
        )
        ->create();

    $archives = resolve(PageArchiveService::class)->getArchivedCountsByMonth(
        site: $site,
        language: $siteDomain->language,
        group: BlogTypeGroupEnum::Article->value,
        paginate: true,
        perPage: 10,
    );

    throw_unless($archives instanceof LengthAwarePaginator, LogicException::class);

    expect(collect($archives->items())->map(
        static fn (ArchiveMonthData $archive): array => [$archive->year, $archive->month, $archive->total],
    )->all())->toBe([
        [2023, 3, 2],
        [2023, 2, 1],
        [2023, 1, 1],
    ]);
});

test('archives page list articles archives by month/year', function (): void {
    $blogCreator = resolve(BlogCreator::class);

    $siteDomain = SiteDomain::factory()->default()->create();
    $site = $siteDomain->site;

    $blogCreator->createArticlePageType();
    $blogPage = $blogCreator->createBlogPage($site);
    $archivesPage = $blogCreator->createArchivesPage($blogPage);
    $archivePage = $blogCreator->createArchivePage($archivesPage);
    $articleLayout = $blogCreator->createArticleLayout();
    $tagsPage = $blogCreator->createTagsPage($site, $blogPage);
    $blogCreator->createTagPage($site, $tagsPage);
    $archivesPageUrl = blogTestPageUrl($archivesPage->pageUrl);
    $archivesPageTranslation = blogTestTranslation($archivesPage->translation);
    $archivePageUrl = blogTestPageUrl($archivePage->pageUrl);

    $articles = Article::factory()
        ->site($site)
        ->layout($articleLayout)
        ->withTranslations($site->languages)
        ->forEachSequence(
            ['name' => 'Archive listing article 1', 'visible_from' => '2023-01-01'],
            ['name' => 'Archive listing article 2', 'visible_from' => '2023-02-01'],
            ['name' => 'Archive listing article 3', 'visible_from' => '2023-03-01'],
        )
        ->create();

    expect($archivesPage)->toBeInstanceOf(Page::class);
    expect($archivesPage->blueprint?->key)->toBe('system');
    expect($archivesPage->layout?->name)->toBe('Archives');
    expect($archivesPage->parent?->name)->toBe('Blog');

    get($archivesPageUrl->full_url)
        ->assertOk()
        ->assertElementExists(
            'title',
            fn (AssertElement $elm): BaseAssert => $elm->containsText((string) $archivesPageTranslation->meta_title),
        )
        ->assertElementExists(
            'h1',
            fn (AssertElement $elm): BaseAssert => $elm->containsText((string) $archivesPageTranslation->title),
        )
        ->assertElementExists(
            '.widget-archives',
            fn (AssertElement $elm): BaseAssert => $elm->contains('.widget-archives-month', count: 3)
                ->each(
                    '.widget-archives-month',
                    fn (AssertElement $month, int $index): BaseAssert => $month->find(
                        'a',
                        fn (AssertElement $link): BaseAssert => $link->has(
                            'href',
                            GenerateArchiveUrlAction::run(
                                $archivePageUrl,
                                new ArchiveMonthData(
                                    year: 2023,
                                    month: 3 - $index,
                                ),
                            ),
                        ),
                    ),
                ),
        );
});

test('archive page list articles by month/year', function (): void {
    $blogCreator = resolve(BlogCreator::class);

    // The title names the month, and a language drawn by chance can write it another way.
    $siteDomain = SiteDomain::factory()->default()->createOne(['language_id' => Language::factory()->english()]);
    $site = $siteDomain->site;

    $blogPage = $blogCreator->createBlogPage($site);
    $archivesPage = $blogCreator->createArchivesPage($blogPage);
    $archivePage = $blogCreator->createArchivePage($archivesPage);
    $blogCreator->createArticlePageType();
    $articleLayout = $blogCreator->createArticleLayout();
    $archivePageUrl = blogTestPageUrl($archivePage->pageUrl);

    $publishDate = CarbonImmutable::now()->subMonth();

    $articles = Article::factory()
        ->count(3)
        ->site($siteDomain->site)
        ->layout($articleLayout)
        ->withTranslations($site->languages)
        ->state([
            'visible_from' => fake()->dateTimeBetween($publishDate->startOfMonth(), $publishDate->endOfMonth()),
        ])
        ->sequence(fn (Sequence $sequence): array => ['name' => 'Archive month article ' . $sequence->index])
        ->create();

    expect($archivePage)->toBeInstanceOf(Page::class);
    expect($archivePage->blueprint?->name)->toBe('Archive Page');
    expect($archivePage->layout?->name)->toBe('Results');
    expect($archivePage->parent?->name)->toBe('Archives');
    expect($archivePage->pageUrl?->url)->toBe('/blog/archives/*');
    expect($archivePage->getAncestors(['name'])->pluck('name')->sort()->values()->toArray())
        ->toEqual(['Archives', 'Blog']);

    $archiveUrl = GenerateArchiveUrlAction::run($archivePageUrl, ArchiveMonthData::fromDate($publishDate));

    $response = get($archiveUrl);

    $response
        ->assertOk()
        ->assertDontSeeText('no-results');

    $response
        ->assertElementExists(
            'title',
            fn (AssertElement $elm): BaseAssert => $elm->containsText(
                __($archivePage->title, ['archive_month' => $publishDate->format('F'), 'archive_year' => $publishDate->year]),
            ),
        );
});

test('the archive sidebar fills two slides with the latest articles', function (): void {
    EnsureArticlePublishingDefaultsAction::run();

    $blogCreator = resolve(BlogCreator::class);
    $site = SiteDomain::factory()->default()->create()->site;
    $archivesPage = $blogCreator->createArchivesPage($blogCreator->createBlogPage($site));
    $archivePage = $blogCreator->createArchivePage($archivesPage);
    $publishDate = CarbonImmutable::now()->subMonth()->startOfMonth();

    $articles = Article::factory()
        ->count(7)
        ->site($site)
        ->layout($blogCreator->createArticleLayout())
        ->type($blogCreator->createArticlePageType())
        ->withTranslations($site->languages)
        ->sequence(fn (Sequence $sequence): array => [
            'name' => 'Sidebar article ' . $sequence->index,
            'visible_from' => $publishDate->addDays($sequence->index),
        ])
        ->create();

    expect($articles->modelKeys())->toContain($archivePage->getKey());

    get(GenerateArchiveUrlAction::run(blogTestPageUrl($archivePage->pageUrl), ArchiveMonthData::fromDate($publishDate)))
        ->assertOk()
        ->assertElementExists(
            '.widget-article-pod ul',
            function (AssertElement $elm) use ($articles): BaseAssert {
                // Includes the article that shares its number with the archive page.
                foreach ($articles->slice(1) as $article) {
                    $elm->containsText((string) blogTestTranslation(blogTestArticle($article)->translation)->title);
                }

                return $elm->contains('li', count: 6);
            },
        );
});

test('archive page returns not found when selected month has no articles', function (): void {
    $blogCreator = resolve(BlogCreator::class);

    $siteDomain = SiteDomain::factory()->default()->create();
    $site = $siteDomain->site;

    $blogPage = $blogCreator->createBlogPage($site);
    $archivesPage = $blogCreator->createArchivesPage($blogPage);
    $archivePage = $blogCreator->createArchivePage($archivesPage);
    $articleLayout = $blogCreator->createArticleLayout();
    $archivePageUrl = blogTestPageUrl($archivePage->pageUrl);

    Article::factory()
        ->site($site)
        ->layout($articleLayout)
        ->withTranslations($site->languages)
        ->create(['visible_from' => '2024-10-01']);

    $archiveUrl = GenerateArchiveUrlAction::run($archivePageUrl, new ArchiveMonthData(year: 2024, month: 11));

    get($archiveUrl)
        ->assertNotFound();
});

test('archives sitemap formats archive page urls without wildcard', function (): void {
    $blogCreator = resolve(BlogCreator::class);

    $siteDomain = SiteDomain::factory()->default()->create();
    $site = $siteDomain->site;

    $blogPage = $blogCreator->createBlogPage($site);
    $archivesPage = $blogCreator->createArchivesPage($blogPage);
    $archivePage = $blogCreator->createArchivePage($archivesPage);
    $archivePageUrl = blogTestPageUrl($archivePage->pageUrl);
    $archiveMonth = new ArchiveMonthData(year: 2025, month: 3);

    $sitemap = new ArchivesSitemap($site, $siteDomain, $siteDomain->language);
    $sitemapPage = $sitemap->format($archiveMonth, $archivePage);

    expect($sitemapPage->url)
        ->toBe(GenerateArchiveUrlAction::run($archivePageUrl, $archiveMonth))
        ->not->toContain('*');
});

test('archives sitemap rejects an archive page without a persisted url', function (): void {
    $blogCreator = resolve(BlogCreator::class);

    $siteDomain = SiteDomain::factory()->default()->create();
    $site = $siteDomain->site;

    $blogPage = $blogCreator->createBlogPage($site);
    $archivesPage = $blogCreator->createArchivesPage($blogPage);
    $archivePage = $blogCreator->createArchivePage($archivesPage);

    $archivePage->pageUrls()->delete();
    $archivePage->unsetRelation('pageUrl');

    // The relation must report a missing URL as null. It previously used
    // withDefault(), which hydrated an unsaved placeholder and made every
    // downstream existence check silently pass.
    expect($archivePage->pageUrl)->toBeNull();

    $sitemap = new ArchivesSitemap($site, $siteDomain, $siteDomain->language);

    expect(fn (): mixed => $sitemap->format(new ArchiveMonthData(year: 2025, month: 3), $archivePage))
        ->toThrow(LogicException::class);
});

test('shows the archive link month in the active locale', function (string $locale, string $label): void {
    $blogCreator = resolve(BlogCreator::class);
    $siteDomain = SiteDomain::factory()->default()->create();
    $site = $siteDomain->site;
    $blogPage = $blogCreator->createBlogPage($site);
    $archivesPage = $blogCreator->createArchivesPage($blogPage);
    $archivePage = $blogCreator->createArchivePage($archivesPage);
    $archivePageUrl = blogTestPageUrl($archivePage->pageUrl);
    $archiveMonth = new ArchiveMonthData(year: 2026, month: 3, total: 2);

    $originalLocale = app()->getLocale();
    app()->setLocale($locale);

    try {
        $link = ArchiveLinkData::fromArchive($archivePageUrl, $archiveMonth, null);

        expect($link->label)->toBe($label)
            ->and($link->url)->toEndWith('/2026-03');
    } finally {
        app()->setLocale($originalLocale);
    }
})->with([
    'German' => ['de', 'März 2026'],
    'English' => ['en', 'March 2026'],
]);

test('archives sitemap labels follow the target language, not the application locale', function (string $locale, string $label): void {
    $blogCreator = resolve(BlogCreator::class);
    $language = Language::factory()->forCountry('Target', $locale, $locale, $locale, 1, true)->create();
    $siteDomain = SiteDomain::factory()->default()->language($language)->create();
    $site = $siteDomain->site;
    $blogPage = $blogCreator->createBlogPage($site);
    $archivePage = $blogCreator->createArchivePage($blogCreator->createArchivesPage($blogPage));
    $archiveMonth = new ArchiveMonthData(year: 2026, month: 3, total: 2);

    $originalLocale = app()->getLocale();
    app()->setLocale('en');

    try {
        $sitemapPage = new ArchivesSitemap($site, $siteDomain, $language)->format($archiveMonth, $archivePage);

        expect($sitemapPage->label)->toBe($label . ' (2)');
    } finally {
        app()->setLocale($originalLocale);
    }
})->with([
    'German target' => ['de', 'März 2026'],
    'English target' => ['en', 'March 2026'],
]);

test('error page when no articles found for given month/year', function (string $slug): void {
    $blogCreator = resolve(BlogCreator::class);

    $siteDomain = SiteDomain::factory()->default()->create();
    $site = $siteDomain->site;

    $blogPage = $blogCreator->createBlogPage($site);
    $archivesPage = $blogCreator->createArchivesPage($blogPage);
    $archivePage = $blogCreator->createArchivePage($archivesPage);
    $archivePageUrl = blogTestPageUrl($archivePage->pageUrl);

    $archiveUrl = $archivePageUrl->full_url . $slug;

    get($archiveUrl)
        ->assertNotFound();
})->with(['/2000-01', '/text-06']);

test('german archives page and archive page render month names in German', function (): void {
    $blogCreator = resolve(BlogCreator::class);

    $german = Language::factory()->forCountry('German', 'de', 'de', 'de', 1, true)->create();
    $site = SiteDomain::factory()->default()->language($german)->create()->site;

    $blogCreator->createArticlePageType();
    $blogPage = $blogCreator->createBlogPage($site);
    $archivesPage = $blogCreator->createArchivesPage($blogPage);
    $archivePage = $blogCreator->createArchivePage($archivesPage);
    $articleLayout = $blogCreator->createArticleLayout();
    $archivesPageUrl = blogTestPageUrl($archivesPage->pageUrl);
    $archivePageUrl = blogTestPageUrl($archivePage->pageUrl);

    Article::factory()
        ->site($site)
        ->layout($articleLayout)
        ->withTranslations($site->languages)
        ->create(['name' => 'German month article', 'visible_from' => '2023-03-01']);

    $originalLocale = app()->getLocale();

    try {
        get($archivesPageUrl->full_url)
            ->assertOk()
            ->assertSee('März 2023')
            ->assertDontSee('March 2023');

        get(GenerateArchiveUrlAction::run($archivePageUrl, new ArchiveMonthData(year: 2023, month: 3)))
            ->assertOk()
            ->assertSee('März')
            ->assertDontSee('Articles from March');
    } finally {
        app()->setLocale($originalLocale);
    }
});

test('archives sitemap skips a blog ancestor whose url became a stand-alone redirect', function (): void {
    $blogCreator = resolve(BlogCreator::class);
    $siteDomain = SiteDomain::factory()->default()->create();
    $site = $siteDomain->site;
    $blogPage = $blogCreator->createBlogPage($site);
    $archivesPage = $blogCreator->createArchivesPage($blogPage);
    $blogCreator->createArchivePage($archivesPage);
    // A site seeder turned the Blog page's own URL row into a stand-alone redirect, leaving the page with no URL.
    $blogPage->pageUrl?->update(['pageable_type' => null, 'pageable_id' => null, 'type' => 'redirect', 'target_url' => '/newsletter']);

    $nodes = new ArchivesSitemap($site, $siteDomain, $siteDomain->language)->fetch();

    $top = $nodes->first();

    expect($nodes)->toHaveCount(1)
        ->and($top)->toBeInstanceOf(SitemapPageData::class);

    throw_unless($top instanceof SitemapPageData, RuntimeException::class, 'Expected a sitemap node.');

    expect($top->pageId)->toBe($archivesPage->id)
        ->and($top->url)->toBe($archivesPage->fresh()?->pageUrl?->full_url);
});

test('the archives page links to the oldest month of a blog that is years old', function (): void {
    $blogCreator = resolve(BlogCreator::class);
    $site = SiteDomain::factory()->default()->create()->site;
    $blogCreator->createArticlePageType();
    $archivesPage = $blogCreator->createArchivesPage($blogCreator->createBlogPage($site));
    $archivePage = $blogCreator->createArchivePage($archivesPage);
    $firstMonth = CarbonImmutable::parse('2021-01-10');

    Article::factory()
        ->count(20)
        ->site($site)
        ->layout($blogCreator->createArticleLayout())
        ->withTranslations($site->languages)
        ->sequence(fn (Sequence $sequence): array => [
            'name' => 'Monthly article ' . $sequence->index,
            'visible_from' => $firstMonth->addMonths($sequence->index),
        ])
        ->create();

    get(blogTestPageUrl($archivesPage->pageUrl)->full_url)
        ->assertOk()
        ->assertSee(GenerateArchiveUrlAction::run(blogTestPageUrl($archivePage->pageUrl), ArchiveMonthData::fromDate($firstMonth)), false);
});
