<?php

declare(strict_types=1);

namespace Capell\Blog\Support;

use Capell\Blog\Data\ArchiveMonthData;
use Capell\Blog\Enums\CacheEnum;
use Capell\Blog\Models\Article;
use Capell\Core\Actions\PublicRead\PageUrlsArePubliclyReadableAction;
use Capell\Core\Data\Database\SqlFragment;
use Capell\Core\Enums\Database\DatabaseDateOperation;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Facades\CapellDatabase;
use Capell\Core\Models\Language;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Support\PublicRead\PublicPageReadEligibilityRegistry;
use Capell\Core\Support\PublicRead\PublicReadEligibilityState;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use stdClass;

class PageArchiveService
{
    /**
     * Returns archive counts grouped by year and month, optionally paginated.
     *
     * @param  bool  $paginate  Whether to paginate the results
     * @param  int|null  $perPage  Number of items per page if paginating
     * @return LengthAwarePaginator<int, ArchiveMonthData>|Collection<int, ArchiveMonthData>
     */
    public function getArchivedCountsByMonth(
        Site $site,
        Language $language,
        string $group,
        bool $paginate = false,
        ?int $perPage = null,
        ?string $paginationKey = null,
    ): LengthAwarePaginator|Collection {
        $version = Cache::store()->get(CacheEnum::archivesVersion($site->id, $language->id), 0);
        $version = is_numeric($version) ? (int) $version : 0;

        $closed = $this->closedArticleIds($site, $language, $group, $version);

        if (! $paginate) {
            $cacheKey = CacheEnum::archives($site->id, $language->id, $group, $perPage, null, $version)
                . ($closed === [] ? '' : ':without-' . hash('xxh128', implode(',', $closed)));

            // Plain numbers, under a key of their own: a cache that gives back no objects still gives back these, and
            // an earlier version never finds them in place of its own.
            /** @var list<array{year: int, month: int, total: int}> $archives */
            $archives = CapellCore::rememberCache(
                $cacheKey . ':numbers',
                function () use ($site, $language, $group, $perPage, $paginationKey, $closed): array {
                    $archives = $this->queryArchivedCountsByMonth($site, $language, $group, false, $perPage, $paginationKey, $closed);

                    return array_map(
                        static fn (ArchiveMonthData $archive): array => ['year' => $archive->year, 'month' => $archive->month, 'total' => $archive->total],
                        array_values($archives instanceof Collection ? $archives->all() : $archives->items()),
                    );
                },
            );

            return new Collection(array_map(
                static fn (array $archive): ArchiveMonthData => new ArchiveMonthData($archive['year'], $archive['month'], $archive['total']),
                $archives,
            ));
        }

        return $this->queryArchivedCountsByMonth($site, $language, $group, $paginate, $perPage, $paginationKey, $closed);
    }

    /**
     * The months to hand to search engines. A month is counted without the articles that may not be listed, so one
     * holding nothing else is left out.
     *
     * @param  Closure(Article): bool  $mayBeListed
     * @return Collection<int, ArchiveMonthData>
     */
    public function getListedCountsByMonth(Site $site, Language $language, string $group, Closure $mayBeListed): Collection
    {
        $unlisted = [];

        foreach ($this->archivedArticles($site, $language, $group)->with(['blueprint', 'translations'])->lazyById(500) as $article) {
            if (! $mayBeListed($article)) {
                $unlisted[] = $article->id;
            }
        }

        $archives = $this->queryArchivedCountsByMonth($site, $language, $group, false, null, null, $unlisted);

        return $archives instanceof Collection ? $archives : new Collection($archives->items());
    }

    /**
     * The articles that visitors cannot open, so that no month counts them.
     *
     * @return list<int>
     */
    private function closedArticleIds(Site $site, Language $language, string $group, int $version): array
    {
        if (! resolve(PublicPageReadEligibilityRegistry::class)->hasContributors()) {
            return [];
        }

        /** @return list<int> */
        $find = function () use ($site, $language, $group): array {
            $closed = [];

            $this->archivedArticles($site, $language, $group)->select(['id', 'site_id'])->chunkById(500, function (Collection $articles) use ($language, &$closed): void {
                $addresses = PageUrl::query()
                    ->with('siteDomain')
                    ->where('pageable_type', (new Article)->getMorphClass())
                    ->whereIn('pageable_id', $articles->modelKeys())
                    ->where('language_id', $language->id)
                    ->whereNull('type')
                    ->enabled()
                    ->get();

                $isOpen = PageUrlsArePubliclyReadableAction::run($addresses->all());

                foreach ($addresses as $position => $address) {
                    if (! $isOpen[$position]) {
                        $closed[] = (int) $address->pageable_id;
                    }
                }
            });

            return array_values(array_unique($closed));
        };

        // Kept while the rules are the same; rules that cannot be read are asked every time.
        $rules = resolve(PublicReadEligibilityState::class)->stamp($site->id)?->key();

        if ($rules === null) {
            return $find();
        }

        /** @var list<int> $closed */
        $closed = CapellCore::rememberCache(CacheEnum::archives($site->id, $language->id, $group, null, null, $version) . ':closed-' . $rules, $find);

        return $closed;
    }

    /**
     * @return Builder<Article>
     */
    private function archivedArticles(Site $site, Language $language, string $group): Builder
    {
        return Article::query()
            ->whereHas(
                'blueprint',
                function (Builder $query) use ($group): void {
                    // Not visible(): MySQL answers "unknown" about a hidden setting that was never set, which left every
                    // article out of the archive.
                    $query->where('group', $group)->enabled()->where(
                        fn (Builder $query): Builder => $query->whereNull($query->qualifyColumn('meta->hidden'))
                            ->orWhereJsonDoesntContain($query->qualifyColumn('meta->hidden'), true),
                    );
                },
            )
            ->whereHas(
                'translation',
                function (Builder $query) use ($language): void {
                    $query->where('language_id', $language->id);
                },
            )
            ->where('site_id', $site->id)
            ->publishedDate();
    }

    /**
     * @param  list<int>  $exceptArticleIds
     * @return LengthAwarePaginator<int, ArchiveMonthData>|Collection<int, ArchiveMonthData>
     */
    private function queryArchivedCountsByMonth(
        Site $site,
        Language $language,
        string $group,
        bool $paginate,
        ?int $perPage,
        ?string $paginationKey,
        array $exceptArticleIds = [],
    ): LengthAwarePaginator|Collection {
        $query = $this->archivedArticles($site, $language, $group);
        $dialect = CapellDatabase::for($query->getModel())->queryDialect();
        $publishedAt = ArchivePublishedAtExpression::for($query);
        $year = $dialect->date(DatabaseDateOperation::Year, $publishedAt);
        $month = $dialect->date(DatabaseDateOperation::Month, $publishedAt);

        $query
            ->selectRaw('COUNT(*) as total');

        if ($exceptArticleIds !== []) {
            $query->whereKeyNot($exceptArticleIds);
        }

        new SqlFragment($year->sql . ' as year', $year->bindings)
            ->applySelect($query->getQuery());
        new SqlFragment($month->sql . ' as month', $month->bindings)
            ->applySelect($query->getQuery());

        $group = new SqlFragment(
            $year->sql . ', ' . $month->sql,
            [...$year->bindings, ...$month->bindings],
        );
        $query->getQuery()->groupBy($group->expression());
        $query->getQuery()->addBinding($group->bindings, 'groupBy');

        $query->getQuery()->orderBy($year->expression(), 'desc');
        $query->getQuery()->addBinding($year->bindings, 'order');
        $query->getQuery()->orderBy($month->expression(), 'desc');
        $query->getQuery()->addBinding($month->bindings, 'order');

        if ($paginate) {
            $paginator = $query->getQuery()->paginate($perPage ?? 15, pageName: $paginationKey ?? 'page');

            $paginator->getCollection()->transform(fn (stdClass $row): ArchiveMonthData => new ArchiveMonthData(
                (int) $row->year,
                (int) $row->month,
                (int) $row->total,
            ));

            return $paginator;
        }

        return $query->getQuery()
            ->get()
            ->map(
                fn (stdClass $row): ArchiveMonthData => new ArchiveMonthData(
                    (int) $row->year,
                    (int) $row->month,
                    (int) $row->total,
                ),
            );
    }
}
