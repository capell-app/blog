<?php

declare(strict_types=1);

namespace Capell\Blog\Actions;

use Capell\Blog\Models\Article;
use Capell\Core\Events\FrontendSurrogateKeysInvalidated;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Clears what an article's tags decide once they change. Attaching or detaching a tag writes only the pivot table,
 * so no model event reaches the stored pages. A tag page the article joins never recorded it, and tag lists across
 * the site count only tags that have articles, so every stored page of the article's site goes, as when an article
 * is first published. The Blog data cache is cleared first, so a page stored again straight after reads the new tags.
 */
final class ClearArticleTagChangeCacheAction
{
    use AsFake;
    use AsObject;

    /** @param iterable<int, Article> $articles */
    public function handle(iterable $articles): void
    {
        $articles = Collection::make($articles)->values();

        if ($articles->isEmpty()) {
            return;
        }

        // Inside a transaction (creating an article is one) a request could otherwise rebuild the data cache from the
        // tags as they were before the commit.
        DB::afterCommit(fn () => $this->clear($articles));
    }

    /** @param Collection<int, Article> $articles */
    private function clear(Collection $articles): void
    {
        ClearBlogContentCacheAction::run($articles);

        $siteKeys = $articles
            ->map(fn (Article $article): mixed => $article->site_id)
            ->filter(fn (mixed $siteId): bool => is_numeric($siteId))
            ->map(fn (mixed $siteId): string => sprintf('site-%d', (int) $siteId))
            ->unique()
            ->values()
            ->all();

        if ($siteKeys !== []) {
            event(new FrontendSurrogateKeysInvalidated($siteKeys));
        }
    }
}
