<?php

declare(strict_types=1);

namespace Capell\Blog\Actions;

use Capell\Blog\Models\Article;
use Capell\Core\Support\Media\MediaModel;
use Closure;
use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;
use Illuminate\Database\Eloquent\Builder;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Spatie\MediaLibrary\MediaCollections\Models\Media as SpatieMedia;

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
            $query->where($this->withoutImage(...))
                ->orWhereDoesntHave('translations', $this->withMetaText('summary'))
                ->orWhereDoesntHave('translations', $this->withMetaText('description'));
        });
    }

    /** @param  Builder<Article>  $query */
    private function withoutImage(Builder $query): void
    {
        $query->whereDoesntHave('image');

        // A picture chosen from the library of a package is named by the article and belongs to none.
        if (! is_a(MediaModel::class(), SpatieMedia::class, true)) {
            $query->whereNull('meta->image_id');
        }
    }

    private function withMetaText(string $key): Closure
    {
        return static fn (BuilderContract $query): BuilderContract => $query
            ->whereNotNull('meta->' . $key)
            ->where('meta->' . $key, '!=', '');
    }
}
