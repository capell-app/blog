<?php

declare(strict_types=1);

use Capell\Blog\Bridges\SiteDiscovery\BlogPublicUrlContributor;
use Capell\Blog\Data\ArchiveMonthData;
use Capell\Blog\Enums\BlogTypeGroupEnum;
use Capell\Blog\Models\Article;
use Capell\Blog\Support\Creator\BlogCreator;
use Capell\Blog\Support\PageArchiveService;
use Capell\Core\Contracts\PublicRead\EvaluatesPublicPageReadCandidatesIndividually;
use Capell\Core\Contracts\PublicRead\PublicPageReadEligibility;
use Capell\Core\Data\PublicRead\PublicPageReadCandidateData;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\PublicRead\PublicPageReadEligibilityRegistry;
use Capell\DiscoveryFoundation\Data\PublicUrlData;
use Capell\SiteDiscovery\Actions\GenerateSitemapAction;
use Illuminate\Support\Facades\Storage;

/**
 * One article in January and one in February 2023.
 *
 * @return array{SiteDomain, Page, Article}
 */
function archiveListingBlog(): array
{
    Storage::fake(config()->string('capell.sitemap.disk'));

    $creator = resolve(BlogCreator::class);
    $siteDomain = SiteDomain::factory()->default()->create(['status' => true]);
    $site = $siteDomain->site;
    $site->update(['status' => true]);
    $siteDomain->language()->update(['status' => true]);
    $archivePage = $creator->createArchivePage($creator->createArchivesPage($creator->createBlogPage($site)));
    $articles = Article::factory()
        ->site($site)
        ->type($creator->createArticlePageType())
        ->layout($creator->createArticleLayout())
        ->withTranslations($site->languages)
        ->forEachSequence(
            ['name' => 'January', 'visible_from' => '2023-01-10'],
            ['name' => 'February', 'visible_from' => '2023-02-10'],
        )
        ->create();
    $february = $articles->last();
    assert($february instanceof Article);

    return [$siteDomain, $archivePage, $february];
}

/**
 * @return list<string>
 */
function listedArchiveMonths(SiteDomain $siteDomain): array
{
    $xml = GenerateSitemapAction::run($siteDomain->site);
    $urls = new BlogPublicUrlContributor()->publicUrls()->map(fn (PublicUrlData $url): string => $url->canonicalUrl)->implode("\n");
    $months = static function (string $text): array {
        preg_match_all('~/blog/archives/(2023[^\s<]*)~', $text, $matches);
        $found = array_values(array_unique($matches[1]));
        sort($found);

        return $found;
    };

    // The finished sitemap and the address list that site search and other outputs read.
    expect($months($xml))->toBe($months($urls));

    return $months($xml);
}

it('lists the months of a public archive', function (): void {
    [$siteDomain] = archiveListingBlog();

    expect(listedArchiveMonths($siteDomain))->toHaveCount(2);
});

it('leaves out every month of an archive page that is not to be listed', function (array $pageMeta, array $translationMeta): void {
    [$siteDomain, $archivePage] = archiveListingBlog();
    $archivePage->update(['meta' => [...($archivePage->meta ?? []), ...$pageMeta]]);
    $archivePage->translations()->get()->each(fn (mixed $translation): mixed => $translation->update(['meta' => [...($translation->meta ?? []), ...$translationMeta]]));

    expect(listedArchiveMonths($siteDomain))->toBe([]);
})->with([
    'hidden' => [['hidden' => true], []],
    'noindex' => [['robots' => ['noindex']], []],
    'noindex in one line' => [['robots' => 'noindex,nofollow'], []],
    'noindex on the translation' => [[], ['robots' => ['noindex' => true]]],
]);

it('leaves out a month whose only article is not to be listed', function (array $meta): void {
    [$siteDomain, , $february] = archiveListingBlog();
    $february->update(['meta' => [...($february->meta ?? []), ...$meta]]);

    $language = $siteDomain->language;
    assert($language instanceof Language);

    expect(listedArchiveMonths($siteDomain))->toHaveCount(1)
        // Visitors reading the Archives page still find the month: noindex speaks to search engines only.
        ->and(resolve(PageArchiveService::class)->getArchivedCountsByMonth($siteDomain->site, $language, BlogTypeGroupEnum::Article->value))
        ->toHaveCount(2);
})->with([
    'hidden' => [['hidden' => true]],
    'noindex' => [['robots' => ['noindex']]],
]);

it('leaves out an article that is not to be listed', function (array $meta): void {
    [$siteDomain, , $february] = archiveListingBlog();
    $february->update(['meta' => [...($february->meta ?? []), ...$meta]]);
    $url = $february->pageUrl?->full_url;

    expect(GenerateSitemapAction::run($siteDomain->site))->not->toContain($url . '</loc>');
})->with([
    'hidden' => [['hidden' => true]],
    'noindex' => [['robots' => ['noindex']]],
]);

it('counts only articles that visitors can open in the months of the archive', function (bool $paginate): void {
    [$siteDomain, , $february] = archiveListingBlog();
    $language = $siteDomain->language;
    assert($language instanceof Language);
    $months = static fn (): array => collect(resolve(PageArchiveService::class)
        ->getArchivedCountsByMonth($siteDomain->site, $language, BlogTypeGroupEnum::Article->value, $paginate, $paginate ? 10 : null)->all())
        ->map(static fn (ArchiveMonthData $month): int => $month->month)->all();

    expect($months())->toBe([2, 1]);

    resolve(PublicPageReadEligibilityRegistry::class)->register(new readonly class($february->id) implements PublicPageReadEligibility
    {
        use EvaluatesPublicPageReadCandidatesIndividually;

        public function __construct(private int $closed) {}

        public function key(): string
        {
            return 'closed-article';
        }

        public function isPubliclyReadable(PublicPageReadCandidateData $candidate): bool
        {
            return (int) $candidate->pageableId !== $this->closed;
        }
    });

    expect($months())->toBe([1]);
})->with(['whole list' => false, 'with page numbers' => true]);
