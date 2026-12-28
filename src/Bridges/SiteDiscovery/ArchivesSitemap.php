<?php

declare(strict_types=1);

namespace Capell\Blog\Bridges\SiteDiscovery;

use Capell\Blog\Actions\GenerateArchiveUrlAction;
use Capell\Blog\Data\ArchiveMonthData;
use Capell\Blog\Enums\BlogTypeGroupEnum;
use Capell\Blog\Models\Article;
use Capell\Blog\Support\PageArchiveService;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Page;
use Capell\SiteDiscovery\Data\SitemapPageData;
use Capell\SiteDiscovery\Support\Sitemap\AbstractSitemapPages;
use Capell\SiteDiscovery\Support\Sitemap\SitemapChainBuilder;
use Illuminate\Support\Collection;
use LogicException;

class ArchivesSitemap extends AbstractSitemapPages
{
    /**
     * @return Collection<array-key, mixed>
     */
    public function fetch(): Collection
    {
        /** @var class-string<Page> $model */
        $model = Page::class;

        $maybeArchivePage = $model::getFirstPageByTypeForSite('archive', $this->site, $this->language);
        if (! ($maybeArchivePage instanceof Pageable)) {
            return collect([]);
        }

        $archivePage = $maybeArchivePage;
        $archivePage->loadMissing(['blueprint', 'translations']);

        if (! SearchListing::allows($archivePage, $this->language)) {
            return collect([]);
        }

        $monthChildren = $this->getArchiveMonths($archivePage);

        return SitemapChainBuilder::buildFromNearestPageWithUrl($archivePage->parent, $monthChildren, withEditUrl: $this->withEditUrl);
    }

    public function format(ArchiveMonthData $monthData, Page $archivePage): SitemapPageData
    {
        $pageUrl = $archivePage->pageUrl;

        throw_unless($pageUrl !== null, LogicException::class, 'Archive page requires a URL for sitemap generation.');

        $month = $monthData->getDate();
        $month->locale(filled($this->language->locale) ? (string) $this->language->locale : (string) $this->language->code);

        return new SitemapPageData(
            label: $month->translatedFormat('F Y') . ' (' . $monthData->total . ')',
            url: GenerateArchiveUrlAction::run($pageUrl, $monthData),
        );
    }

    /**
     * @return Collection<int, SitemapPageData>
     */
    private function getArchiveMonths(Page $archivePage): Collection
    {
        $archives = resolve(PageArchiveService::class)->getListedCountsByMonth(
            $this->site,
            $this->language,
            BlogTypeGroupEnum::Article->value,
            fn (Article $article): bool => SearchListing::allows($article, $this->language),
        );

        return $archives->map(
            fn (ArchiveMonthData $archive): SitemapPageData => $this->format($archive, $archivePage),
        )->values();
    }
}
