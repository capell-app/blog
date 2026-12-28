<?php

declare(strict_types=1);

namespace Capell\Blog\Bridges\SiteDiscovery;

use Capell\Blog\Enums\BlogTypeGroupEnum;
use Capell\Blog\Models\Article;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Enums\PageOrderEnum;
use Capell\Core\Models\Page;
use Capell\Frontend\Data\PageListingRequestData;
use Capell\Frontend\Support\Loader\PageLoader;
use Capell\SiteDiscovery\Data\SitemapPageData;
use Capell\SiteDiscovery\Support\Sitemap\AbstractSitemapPages;
use Illuminate\Support\Collection;

class ArticlesSitemap extends AbstractSitemapPages
{
    /**
     * @return Collection<array-key, mixed>
     */
    public function fetch(): Collection
    {
        // Locate the Blog page for the site & language
        $blogPage = Page::getFirstPageByTypeForSite('blog', site: $this->site, language: $this->language);
        if (! $blogPage instanceof Pageable) {
            return collect();
        }

        $blogPage->loadMissing(['translation', 'blueprint', 'pageUrl.siteDomain']);

        // Build recursive node: blog page with articles children
        $node = SitemapPageData::fromPage($blogPage, withEditUrl: $this->withEditUrl);

        $articles = PageLoader::list(new PageListingRequestData(
            language: $this->language,
            site: $this->site,
            ordering: PageOrderEnum::Latest,
            pageGroup: BlogTypeGroupEnum::Article->value,
            morphModel: Article::class,
        ));
        $articles->loadMissing(['translation', 'translations', 'blueprint', 'pageUrl.siteDomain']);

        $node->children = $articles->filter(fn (Pageable $child): bool => SearchListing::allows($child, $this->language))->map(
            fn (Pageable $child): SitemapPageData => SitemapPageData::fromPage($child, withEditUrl: $this->withEditUrl),
        )
            ->values();

        return collect([$node]);
    }
}
