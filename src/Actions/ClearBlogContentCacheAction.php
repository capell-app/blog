<?php

declare(strict_types=1);

namespace Capell\Blog\Actions;

use Capell\Blog\Bridges\BlogSearchBridge;
use Capell\Blog\Enums\BlogPageTypeEnum;
use Capell\Blog\Enums\CacheEnum;
use Capell\Blog\Models\Article;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Frontend\Enums\CacheEnum as FrontendCacheEnum;
use Capell\Frontend\Support\Cache\PageListingCache;
use Capell\Frontend\Support\Cache\PublicPageRenderDataCache;
use Capell\Frontend\Support\Cache\PublicUrlMissCache;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class ClearBlogContentCacheAction
{
    use AsFake;
    use AsObject;

    /**
     * One article, or many at once (a tag merge or a bulk tag action): the site-wide caches of each site are cleared
     * once, however many of its articles changed.
     *
     * @param  Article|iterable<int, Article>  $articles
     */
    public function handle(Article|iterable $articles): void
    {
        $articles = $articles instanceof Article ? [$articles] : $articles;
        $pages = [];
        $siteIds = [];

        // The sites are read now: once the save has finished the original site an article moved from is gone.
        foreach ($articles as $article) {
            $articleSiteIds = array_values(collect([$article->site_id, $article->getOriginal('site_id')])
                ->filter(fn (mixed $siteId): bool => is_numeric($siteId))
                ->map(fn (mixed $siteId): int => (int) $siteId)
                ->unique()
                ->all());
            $siteIds = [...$siteIds, ...$articleSiteIds];

            if (is_numeric($article->getKey())) {
                $pages[] = ['id' => (int) $article->getKey(), 'types' => $this->pageTypes($article), 'class' => $article::class, 'sites' => $articleSiteIds];
            }
        }

        $siteIds = array_values(array_unique($siteIds));

        // Inside a transaction a request served before the commit would otherwise rebuild the listings from the old
        // rows under the new counters, and keep them until the next edit. Outside one this runs at once.
        DB::afterCommit(fn () => $this->clear($pages, $siteIds));
    }

    /**
     * @param  list<array{id: int, types: list<class-string>, class: class-string<Article>, sites: list<int>}>  $pages
     * @param  list<int>  $siteIds
     */
    private function clear(array $pages, array $siteIds): void
    {
        BlogSearchBridge::flushRegistry();

        // An address remembered as unknown while the article was a draft or scheduled must not outlast publication.
        PublicUrlMissCache::invalidate();

        foreach ($pages as $page) {
            CapellCore::removeCacheKey(CacheEnum::pageTags($page['id']));
        }

        foreach ($siteIds as $siteId) {
            $site = Site::query()
                ->with(['language', 'siteDomains.language'])
                ->find($siteId);

            if (! $site instanceof Site) {
                continue;
            }

            $languageIds = $site->getAllLanguages()
                ->map(fn (Language $language): int => (int) $language->getKey())
                ->unique();
            $sitePages = array_filter($pages, fn (array $page): bool => in_array($siteId, $page['sites'], true));

            foreach ($languageIds as $languageId) {
                $this->clearSiteLanguageCache($siteId, $languageId);

                foreach ($sitePages as $page) {
                    $this->clearArticlePageCache($page, $siteId, $languageId);
                }
            }

            $this->clearSiteLanguageAgnosticCache($siteId);
        }
    }

    /** @return list<class-string> */
    private function pageTypes(Article $article): array
    {
        return array_values(array_unique([
            $article::class,
            Relation::getMorphedModel($article->getMorphClass()) ?? $article::class,
        ]));
    }

    /** @param array{id: int, types: list<class-string>, class: class-string<Article>, sites: list<int>} $page */
    private function clearArticlePageCache(array $page, int $siteId, int $languageId): void
    {
        foreach ($page['types'] as $pageType) {
            CapellCore::removeCacheKey(FrontendCacheEnum::pageModel($pageType, $page['id'], $siteId, $languageId));
        }

        resolve(PublicPageRenderDataCache::class)->invalidate($page['class'], $page['id'], $siteId, $languageId);
    }

    private function clearSiteLanguageCache(int $siteId, int $languageId): void
    {
        foreach ([
            BlogPageTypeEnum::Blog,
            BlogPageTypeEnum::Archive,
            BlogPageTypeEnum::Tag,
        ] as $pageType) {
            CapellCore::removeCacheKey(CacheEnum::blogPage($siteId, $languageId, $pageType->value));
        }

        CapellCore::removeCacheKey(CacheEnum::archivePage($siteId, $languageId));
        CapellCore::removeCacheKey(CacheEnum::tagResultsPage($siteId, $languageId));
        // Which articles a listing holds changes with their dates as well as their text, so an edit that touches
        // no translation (publishing a draft, bringing a scheduled date forward) must still rebuild every
        // listing, archive, tag and author page.
        resolve(PageListingCache::class)->invalidateListings($siteId, $languageId);
        $this->incrementArchivesVersion($siteId, $languageId);
        $this->incrementSiteTagsVersion($siteId, $languageId);
    }

    private function clearSiteLanguageAgnosticCache(int $siteId): void
    {
        foreach ([
            BlogPageTypeEnum::Blog,
            BlogPageTypeEnum::Archive,
            BlogPageTypeEnum::Tag,
        ] as $pageType) {
            CapellCore::removeCacheKey(CacheEnum::blogPage($siteId, 'null', $pageType->value));
        }
    }

    private function incrementSiteTagsVersion(int $siteId, int $languageId): void
    {
        $key = CacheEnum::siteTagsVersion($siteId, $languageId);
        $this->incrementCacheVersion($key);
    }

    private function incrementArchivesVersion(int $siteId, int $languageId): void
    {
        $key = CacheEnum::archivesVersion($siteId, $languageId);
        $this->incrementCacheVersion($key);
    }

    private function incrementCacheVersion(string $key): void
    {
        $cache = Cache::store();
        $cache->add($key, 0);

        $incremented = $cache->increment($key);

        if (is_int($incremented)) {
            return;
        }

        $cache->forever($key, ((int) $cache->get($key, 0)) + 1);
    }
}
