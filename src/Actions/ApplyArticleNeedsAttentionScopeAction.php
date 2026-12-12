<?php

declare(strict_types=1);

namespace Capell\Blog\Actions;

use Capell\Blog\Models\Article;
use Closure;
use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;
use Illuminate\Database\Eloquent\Builder;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Narrows an article query to articles that are not ready to share: no
 * featured image, no excerpt in any language, or no SEO description in any
 * language. The list tile, the table filter and the editor checklist all use
 * this one definition.
 */
final class ApplyArticleNeedsAttentionScopeAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  Builder<Article>  $query
     * @return Builder<Article>
     */
    public function handle(Builder $query): Builder
    {
        return $query->where(function (Builder $query): void {
            $query->whereDoesntHave('image')
                ->orWhereDoesntHave('translations', self::withMetaText('summary'))
                ->orWhereDoesntHave('translations', self::withMetaText('description'));
        });
    }

    private static function withMetaText(string $key): Closure
    {
        return static fn (BuilderContract $query): BuilderContract => $query
            ->whereNotNull('meta->' . $key)
            ->where('meta->' . $key, '!=', '');
    }
}
