<?php

declare(strict_types=1);

namespace Capell\Blog\Actions;

use Capell\Blog\Data\BlogResultItemData;
use Capell\Blog\Data\BlogResultsViewData;
use Capell\Blog\Models\Article;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Enums\AssetComponentEnum;
use Capell\Core\Support\PublicRead\PublicPageTextRegistry;
use Capell\Frontend\Contracts\RenderedModelTracker;
use Capell\Frontend\Facades\Frontend;
use Capell\Frontend\Support\View\PublicModelMeta;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class BuildBlogResultsViewDataAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  Collection<array-key, mixed>|LengthAwarePaginator<array-key, mixed>|null  $results
     */
    public function handle(Collection|LengthAwarePaginator|null $results): BlogResultsViewData
    {
        $page = Frontend::page();
        $translation = $page instanceof Model && $page->relationLoaded('translation')
            ? $page->getRelation('translation')
            : null;

        $columns = (int) PublicModelMeta::get($page, 'columns', 1);

        return new BlogResultsViewData(
            component: (string) data_get($page, 'meta.component', AssetComponentEnum::Page->value),
            componentItem: (string) data_get($page, 'meta.component_item', AssetComponentEnum::Card->value),
            noResultsText: $translation instanceof Model ? PublicModelMeta::get($translation, 'no_results') : null,
            columns: min(3, max(1, $columns)),
            withImage: (bool) PublicModelMeta::get($page, 'with_image', false),
            withPaginationSummary: ! Frontend::getFrontendData('has_pagination_summary'),
            resultItems: $this->prepareResultItems($results),
        );
    }

    /**
     * @param  Collection<array-key, mixed>|LengthAwarePaginator<array-key, mixed>|null  $results
     * @return list<BlogResultItemData>
     */
    private function prepareResultItems(Collection|LengthAwarePaginator|null $results): array
    {
        if ($results === null) {
            return [];
        }

        $items = $results instanceof LengthAwarePaginator
            ? collect($results->items())
            : $results->values();

        // The core hydrator loads the record creator; the byline shows the chosen author.
        $items->filter(fn (mixed $item): bool => $item instanceof Article)->pipe(
            fn (Collection $articles) => new EloquentCollection($articles->values()->all())->loadMissing('author'),
        );

        // The byline shows the author's name, so a cached page must be cleared when that person is renamed.
        foreach ($items as $item) {
            $author = $item instanceof Article ? $item->getRelation('author') : null;

            if ($author instanceof Model) {
                resolve(RenderedModelTracker::class)->track($author);
            }
        }

        // The layout says whether a page's text is hidden, and so whether a summary may be made from it.
        $pages = $items->filter(fn (mixed $item): bool => $item instanceof Pageable && $item instanceof Model)->values();
        new EloquentCollection($pages->all())->loadMissing('layout');
        $listed = array_values($pages->all());
        $hidden = array_combine(array_map(spl_object_id(...), $listed), resolve(PublicPageTextRegistry::class)->areHidden($listed));

        return array_values($items
            ->map(fn (mixed $item): BlogResultItemData => $item instanceof Model
                ? BlogResultItemData::fromModel($item, $hidden[spl_object_id($item)] ?? null)
                : BlogResultItemData::blank())
            ->values()
            ->all());
    }
}
