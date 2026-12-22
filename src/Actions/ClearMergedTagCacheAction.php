<?php

declare(strict_types=1);

namespace Capell\Blog\Actions;

use Capell\Blog\Models\Article;
use Capell\Tags\Models\Tag;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Merging tags moves every assignment onto the kept tag in bulk statements, so no article or pivot event reaches the
 * Blog caches or the stored pages. Once the merge commits, each article the kept tag now carries is cleared as for a
 * tag change on that article: the Blog data caches first, then the stored pages of its site.
 */
final class ClearMergedTagCacheAction
{
    use AsFake;
    use AsObject;

    public function handle(Tag $keptTag): void
    {
        $keptTagId = $keptTag->getKey();

        // The kept tag is saved before the assignments move, so its articles are read once the merge has committed.
        // Every row counts, whatever workspace or state it is in, and only the columns the clear reads are loaded:
        // a tag can carry thousands of articles.
        DB::afterCommit(function () use ($keptTagId): void {
            $article = new Article;
            $articles = Article::query()
                ->withoutGlobalScopes()
                ->select([$article->qualifyColumn($article->getKeyName()), $article->qualifyColumn('site_id')])
                ->whereHas('tags', fn (Builder $query): Builder => $query->whereKey($keptTagId))
                ->get();

            ClearArticleTagChangeCacheAction::run($articles);
        });
    }
}
