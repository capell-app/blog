<?php

declare(strict_types=1);

namespace Capell\Blog\Actions;

use Capell\Blog\Data\ArticleList\ArticleSeoOverviewData;
use Capell\Blog\Models\Article;
use Capell\Core\Models\Translation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Search-snippet health for articles only: how many have no SEO description
 * or SEO title in any language, and how many share an SEO title with another
 * article.
 */
final class BuildArticleSeoOverviewAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  Builder<Article>|null  $query
     */
    public function handle(?Builder $query = null): ArticleSeoOverviewData
    {
        $ids = ($query ?? Article::query())->clone()->pluck((new Article)->qualifyColumn('id'))
            ->map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0);

        if ($ids->isEmpty()) {
            return new ArticleSeoOverviewData(total: 0, missingDescription: 0, missingTitle: 0, duplicateTitles: 0);
        }

        /** @var Collection<int, Collection<int, Translation>> $translations */
        $translations = Translation::query()
            ->where('translatable_type', (new Article)->getMorphClass())
            ->whereIn('translatable_id', $ids->all())
            ->get(['translatable_id', 'meta'])
            ->groupBy(static fn (Translation $translation): int => (int) $translation->translatable_id);

        $missing = static fn (string $key): int => $ids->filter(
            static fn (int $id): bool => ($translations->get($id) ?? collect())
                ->every(static fn (Translation $translation): bool => self::metaText($translation, $key) === ''),
        )->count();

        $titleOwners = [];
        foreach ($translations as $id => $articleTranslations) {
            foreach ($articleTranslations as $translation) {
                $title = mb_strtolower(self::metaText($translation, 'title'));
                if ($title !== '') {
                    $titleOwners[$title][$id] = true;
                }
            }
        }

        $duplicates = collect($titleOwners)
            ->filter(static fn (array $owners): bool => count($owners) > 1)
            ->flatMap(static fn (array $owners): array => array_keys($owners))
            ->unique()
            ->count();

        return new ArticleSeoOverviewData(
            total: $ids->count(),
            missingDescription: $missing('description'),
            missingTitle: $missing('title'),
            duplicateTitles: $duplicates,
        );
    }

    private static function metaText(Translation $translation, string $key): string
    {
        $meta = $translation->meta;
        $value = is_array($meta) ? ($meta[$key] ?? '') : '';

        return is_scalar($value) ? trim((string) $value) : '';
    }
}
