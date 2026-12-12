<?php

declare(strict_types=1);

namespace Capell\Blog\Actions;

use Capell\Blog\Models\Article;
use Capell\Tags\Models\Tag;
use Illuminate\Support\Collection;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Adds or removes the same tags on several articles at once, then clears each
 * article's cached blog listings so tag pages pick up the change. A tag bound to
 * another site is never attached to an article.
 */
final class UpdateArticleTagsAction
{
    use AsFake;
    use AsObject;

    public const string ADD = 'add';

    public const string REMOVE = 'remove';

    /**
     * @param  iterable<int, Article>  $articles
     * @param  array<int, int|string>  $tagIds
     * @return int Number of articles updated.
     */
    public function handle(iterable $articles, array $tagIds, string $mode): int
    {
        $tags = Tag::query()->whereKey(array_map(intval(...), $tagIds))->get(['id', 'site_id']);

        if ($tags->isEmpty()) {
            return 0;
        }

        $updated = 0;
        foreach (Collection::make($articles) as $article) {
            $ids = $tags
                ->filter(fn (Tag $tag): bool => $tag->site_id === null || (int) $tag->site_id === (int) $article->site_id)
                ->modelKeys();

            if ($ids === []) {
                continue;
            }

            if ($mode === self::REMOVE) {
                $article->tags()->detach($ids);
            } else {
                $article->tags()->syncWithoutDetaching($ids);
            }

            ClearBlogContentCacheAction::run($article);
            $updated++;
        }

        return $updated;
    }
}
