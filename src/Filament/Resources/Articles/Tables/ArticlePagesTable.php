<?php

declare(strict_types=1);

namespace Capell\Blog\Filament\Resources\Articles\Tables;

use Capell\Admin\Contracts\Pages\PageTableStatusResolver;
use Capell\Admin\Enums\FilamentColorEnum;
use Capell\Admin\Filament\Actions\ImportHeaderAction;
use Capell\Admin\Filament\Components\Tables\Actions\EditAction;
use Capell\Admin\Filament\Components\Tables\Columns\BlueprintColumn;
use Capell\Admin\Filament\Components\Tables\Columns\DateColumn;
use Capell\Admin\Filament\Components\Tables\Columns\IdentifierColumn;
use Capell\Admin\Filament\Components\Tables\Columns\LanguagesColumn;
use Capell\Admin\Filament\Components\Tables\Columns\MediaLibraryImageColumn;
use Capell\Admin\Filament\Components\Tables\Columns\Page\PageNameColumn;
use Capell\Admin\Filament\Components\Tables\Columns\Page\PagePublishStatusColumn;
use Capell\Admin\Filament\Components\Tables\Columns\SiteColumn;
use Capell\Admin\Filament\Components\Tables\Filters\DateFilter;
use Capell\Admin\Filament\Contracts\HasPageResource;
use Capell\Admin\Filament\Contracts\TableConfigurator;
use Capell\Admin\Filament\Contracts\ValidatesDelete;
use Capell\Admin\Filament\ListKit\ListKit;
use Capell\Admin\Support\Loader\SiteLoader;
use Capell\Admin\Support\PageUrlPresenter;
use Capell\Blog\Actions\ApplyArticleNeedsAttentionScopeAction;
use Capell\Blog\Actions\UpdateArticleTagsAction;
use Capell\Blog\Data\ArticleTranslationCoverageData;
use Capell\Blog\Filament\Actions\DuplicateArticleHeaderAction;
use Capell\Blog\Filament\Resources\Articles\ArticleResource;
use Capell\Blog\Filament\Resources\Articles\Pages\ListArticles;
use Capell\Blog\Models\Article;
use Capell\Core\Actions\GetEditPageResourceUrlAction;
use Capell\Core\Actions\PageDeletedAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Data\Database\SqlFragment;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Facades\CapellDatabase;
use Capell\Core\Models\Language;
use Capell\Core\Models\PageUrl;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\Core\Support\TableName;
use Capell\Tags\Models\Tag;
use Carbon\CarbonInterface;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\Page as ResourcePage;
use Filament\Support\Services\RelationshipJoiner;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;
use LogicException;

class ArticlePagesTable implements TableConfigurator
{
    public const string PUBLISH_STATUS_FILTER = 'publish_status';

    public const string NEEDS_ATTENTION_FILTER = 'needs_attention';

    public const string AUTHOR_FILTER = 'author_id';

    public const string TAGS_FILTER = 'tags';

    public static function configure(Table $table): Table
    {
        $livewire = $table->getLivewire();

        return $table
            ->modifyQueryUsing(self::getTableQuery(...))
            ->defaultSort('updated_at', 'desc')
            ->columns(static::getTableColumns())
            ->emptyStateHeading(self::hasNoAssignedSite() ? __('capell-blog::generic.empty_articles_no_site') : __('capell-blog::generic.empty_articles'))
            ->emptyStateActions($livewire instanceof ListArticles && ! self::hasNoAssignedSite()
                ? [$livewire->newArticleAction(), ImportHeaderAction::make($livewire::class)]
                : [])
            ->filters(static::getTableFilters())
            ->filtersLayout(FiltersLayout::AboveContentCollapsible)
            ->filtersFormWidth('4xl')
            ->filtersFormColumns([
                'sm' => 2,
                'lg' => 3,
            ])
            ->columnManagerColumns(3)
            ->recordClasses(self::recordClasses(...))
            ->recordActions([
                RestoreAction::make(),
                EditAction::make(),
                ActionGroup::make([
                    DuplicateArticleHeaderAction::make(),
                    DeleteAction::make()
                        ->modalHeading(__('capell-blog::article.delete_modal.heading'))
                        ->modalDescription(__('capell-blog::article.delete_modal.description'))
                        ->after(self::afterRecordDeleted(...)),
                ])
                    ->color('gray'),
            ])
            ->toolbarActions([
                self::updateTagsBulkAction(),
                DeleteBulkAction::make()
                    ->authorizeIndividualRecords('delete')
                    ->modalHeading(__('capell-blog::article.delete_bulk_modal.heading'))
                    ->modalDescription(__('capell-blog::article.delete_bulk_modal.description'))
                    ->before(self::beforeBulkDelete(...))
                    ->after(self::afterBulkDelete(...)),
                RestoreBulkAction::make()
                    ->authorizeIndividualRecords('restore'),
                ForceDeleteBulkAction::make()
                    ->authorizeIndividualRecords('forceDelete')
                    ->modalHeading(__('capell-blog::article.force_delete_bulk_modal.heading'))
                    ->modalDescription(__('capell-blog::article.force_delete_bulk_modal.description'))
                    ->after(self::afterBulkForceDelete(...)),
            ])
            ->recordUrl(self::getRecordUrl(...));
    }

    /**
     * @param  Builder<Article>  $query
     * @return Builder<Article>
     */
    protected static function getTableQuery(Builder $query, HasTable $livewire): Builder
    {
        $filterState = $livewire->getTableFilterState('filter');
        $languageId = is_array($filterState) ? ($filterState['language_id'] ?? null) : null;

        return $query
            ->whereHas('site', self::includeTrashedSite(...))
            ->whereHas('blueprint')
            ->with([
                'blueprint',
                'canonicalPage',
                'author',
                'editor',
                'image',
                'site' => self::includeTrashedSite(...),
                'site.siteDomains',
                'site.languages',
                'layout',
                'tags',
                'translation' => fn (BuilderContract $query): BuilderContract => $query->with('language')
                    ->select(['translatable_id', 'translatable_type', 'language_id', 'title', 'meta'])
                    ->when($languageId, static fn (BuilderContract $query, mixed $languageId): BuilderContract => is_numeric($languageId)
                            ? self::applyTranslationLanguageFilter($query, (int) $languageId)
                            : $query),
                'translations.language',
                'type',
                'pageUrls' => self::includeOrderedPageUrls(...),
                'pageUrl.siteDomain',
            ])
            ->tap(resolve(PageTableStatusResolver::class)->modifyQuery(...));
    }

    protected static function recordClasses(Article $record): ?string
    {
        return $record->deleted_at !== null ? 'table-row-warning' : null;
    }

    protected static function afterRecordDeleted(Pageable $record): void
    {
        PageDeletedAction::run($record);
    }

    /**
     * @param  EloquentCollection<int, Model>|Collection<int, Model>|LazyCollection<int, Model>  $records
     */
    protected static function beforeBulkDelete(HasTable&ValidatesDelete $livewire, DeleteBulkAction $action, EloquentCollection|Collection|LazyCollection $records): void
    {
        $records->each(function (Model $record) use ($livewire, $action): void {
            if (! $livewire->validateDelete($record)) {
                $action->cancel();
            }
        });
    }

    /**
     * @param  Collection<array-key, mixed>  $records
     */
    protected static function afterBulkDelete(DeleteBulkAction $action, Collection $records): void
    {
        $records->each(self::afterRecordDeleted(...));
    }

    /**
     * Tells of the articles that are gone. One that could not be deleted is still in the bin.
     *
     * @param  Collection<array-key, mixed>  $records
     */
    protected static function afterBulkForceDelete(Collection $records): void
    {
        $records->whereInstanceOf(Article::class)
            ->reject(static fn (Article $article): bool => $article->exists)
            ->each(self::afterRecordDeleted(...));
    }

    protected static function getRecordUrl(Pageable $record): ?string
    {
        return GetEditPageResourceUrlAction::run($record);
    }

    protected static function includeTrashedSite(BuilderContract $query): BuilderContract
    {
        return $query->withTrashed();
    }

    protected static function applyTranslationLanguageFilter(BuilderContract $query, int $languageId): BuilderContract
    {
        return $query->where('language_id', $languageId);
    }

    protected static function includeOrderedPageUrls(BuilderContract $query): BuilderContract
    {
        return $query->with('siteDomain')->ordered();
    }

    /**
     * @return array<array-key, mixed>
     */
    protected static function getTableColumns(): array
    {
        return [
            MediaLibraryImageColumn::make('image')
                ->label(__('capell-blog::list.columns.featured_image'))
                ->collection('image')
                ->imageSize(40)
                ->toggleable()
                ->alignCenter()
                ->width(0),
            PageNameColumn::make('name')
                ->label(__('capell-admin::table.title'))
                ->getStateUsing(fn (Article $record): string => $record->translation?->title ?: $record->name)
                ->description(self::excerptDescription(...))
                ->wrap()
                ->sortable()
                ->children(false)
                ->ancestors(false)
                ->searchable(query: self::applyNameSearch(...))
                ->toggleable(),
            TextColumn::make('author.name')
                ->label(__('capell-blog::list.columns.author'))
                ->placeholder(__('capell-blog::list.columns.no_author'))
                ->toggleable(),
            TextColumn::make('tag_chips')
                ->label(__('capell-blog::form.tags'))
                ->getStateUsing(self::tagChips(...))
                ->html()
                ->disabledClick()
                ->toggleable(),
            PagePublishStatusColumn::make('publication_state'),
            SiteColumn::make('site.name')
                ->color(FilamentColorEnum::LightGray->value)
                ->hidden(self::shouldHideSiteColumn(...)),
            TextColumn::make('translation_coverage')
                ->label(__('capell-blog::table.language_coverage'))
                ->getStateUsing(fn (Article $record, HasTable $livewire): string => self::translationCoverage($record, $livewire)->languages)
                ->description(fn (Article $record, HasTable $livewire): ?string => self::translationCoverage($record, $livewire)->missingLanguages !== []
                    ? (string) __('capell-blog::table.incomplete_translation', ['languages' => implode(', ', self::translationCoverage($record, $livewire)->missingLanguages)])
                    : null)
                ->wrap(),
            DateColumn::make('visible_from')
                ->label(__('capell-blog::list.columns.published_at'))
                ->getStateUsing(self::publishedAt(...)),
            DateColumn::make('updated_at'),
            IdentifierColumn::make('id'),
            TextColumn::make('translation.title')
                ->label(__('capell-admin::table.title'))
                ->html()
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('url')
                ->label(__('capell-admin::table.url'))
                ->color('primary')
                ->disabledClick()
                ->html()
                ->searchable(query: self::applyUrlSearch(...))
                ->getStateUsing(self::getUrlColumnState(...))
                ->toggleable(isToggledHiddenByDefault: true),
            LanguagesColumn::make('translations.language'),
            TextColumn::make('layout.name')
                ->label(__('capell-admin::table.layout'))
                ->sortable()
                ->limit(30)
                ->size('sm')
                ->color(FilamentColorEnum::LightGray->value)
                ->toggleable(isToggledHiddenByDefault: true)
                ->width(0),
            BlueprintColumn::make('type.name')
                ->toggleable(isToggledHiddenByDefault: true),
            DateColumn::make('created_at'),
            DateColumn::make('deleted_at'),
        ];
    }

    protected static function translationCoverage(Article $record, HasTable $livewire): ArticleTranslationCoverageData
    {
        $languageId = $livewire->getTableFilterState('filter')['language_id'] ?? null;

        return ArticleTranslationCoverageData::fromArticle(
            $record,
            is_numeric($languageId) ? (int) $languageId : null,
        );
    }

    protected static function shouldHideSiteColumn(HasTable $livewire): bool
    {
        return (($livewire instanceof ListRecords && $livewire->activeTab !== null)
                && ! in_array($livewire->getTableFilterState('site_id'), [null, []], true))
            || SiteLoader::getTotalSites() <= 1;
    }

    protected static function getUrlColumnState(Article $record, HasTable $livewire): ?HtmlString
    {
        $pageUrls = $record->getRelation('pageUrls');
        if (! $pageUrls instanceof EloquentCollection) {
            throw new LogicException('Article table URLs must be eager loaded.');
        }

        $pageUrl = null;
        $languageId = $livewire->getTableFilterState('filter')['language_id'] ?? null;
        if ($languageId !== null && $languageId !== '') {
            $pageUrl = $pageUrls->firstWhere('language_id', $languageId);
        }

        $pageUrl ??= $pageUrls->first();

        if ($pageUrl === null) {
            return null;
        }

        $shortUrl = e(Str::limit($pageUrl->url, 40));
        $address = $pageUrl instanceof PageUrl ? PageUrlPresenter::fullUrl($pageUrl) : null;

        // An article of a site without a domain has a path and nothing to open.
        return new HtmlString($address === null ? $shortUrl : '<a href="' . e($address) . '" target="_blank">' . $shortUrl . '</a>');
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    protected static function applyNameSearch(Builder $query, string $search): Builder
    {
        $name = SqlFragment::raw($query->getQuery()->getGrammar()->wrap(TableName::resolve('pages') . '.name'));
        $relevance = CapellDatabase::for($query->getModel())
            ->queryDialect()
            ->textRelevance($name, $search);

        $query->where('name', 'like', sprintf('%%%s%%', $search))
            ->orWhereHas(
                'translations',
                fn (BuilderContract $query): BuilderContract => $query->where('title', 'like', sprintf('%%%s%%', $search)),
            );

        $relevance->applyOrder($query->getQuery());

        return $query;
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    protected static function applyUrlSearch(Builder $query, string $search): Builder
    {
        return $query->whereHas(
            'pageUrl',
            fn (BuilderContract $query): BuilderContract => $query->where('url', 'like', sprintf('%%%s%%', $search))
                ->orWhereHas(
                    'site',
                    fn (BuilderContract $query): BuilderContract => $query->whereHas(
                        'siteDomain',
                        fn (BuilderContract $query): BuilderContract => self::applyFullUrlSearch($query, $search),
                    ),
                )
                ->orWhereHas(
                    'pageable',
                    fn (BuilderContract $query): BuilderContract => $query->where('name', 'like', sprintf('%%%s%%', $search)),
                ),
        );
    }

    protected static function applyFullUrlSearch(BuilderContract $query, string $search): BuilderContract
    {
        $query->whereColumn(TableName::resolve('site_domains') . '.language_id', TableName::resolve('page_urls') . '.language_id');
        $grammar = $query->getQuery()->getGrammar();
        $url = CapellDatabase::for($query->getModel())->queryDialect()->concatenate(
            SqlFragment::raw($grammar->wrap(TableName::resolve('site_domains') . '.scheme')),
            SqlFragment::raw("'://'"),
            SqlFragment::raw($grammar->wrap(TableName::resolve('site_domains') . '.domain')),
            SqlFragment::raw('COALESCE(' . $grammar->wrap(TableName::resolve('site_domains') . '.path') . ", '')"),
            SqlFragment::raw($grammar->wrap(TableName::resolve('page_urls') . '.url')),
        );
        new SqlFragment(
            $url->sql . ' like ?',
            [...$url->bindings, sprintf('%%%s%%', $search)],
        )->applyWhere($query->getQuery());

        return $query;
    }

    /**
     * @return array<array-key, mixed>
     */
    protected static function getTableFilters(): array
    {
        return [
            SelectFilter::make('site_id')
                ->label(__('capell-admin::form.site'))
                ->searchable()
                ->preload()
                ->relationship(
                    name: 'site',
                    titleAttribute: 'name',
                    modifyQueryUsing: static fn (Builder $query): Builder => self::applyOrderedQuery(SiteAccess::current()->scope($query, 'id')),
                ),

            SelectFilter::make('layout_id')
                ->label(__('capell-admin::form.layout'))
                ->searchable()
                ->preload()
                ->relationship(
                    name: 'layout',
                    titleAttribute: 'name',
                    modifyQueryUsing: self::applyEnabledOrderedQuery(...),
                ),

            SelectFilter::make('blueprint_id')
                ->label(__('capell-admin::form.page_type'))
                ->searchable()
                ->preload()
                ->relationship(
                    name: 'type',
                    titleAttribute: 'name',
                    modifyQueryUsing: self::applyBlueprintFilterQuery(...),
                ),

            self::getTagsFilter(),

            SelectFilter::make(self::PUBLISH_STATUS_FILTER)
                ->label(__('capell-admin::table.publish_status'))
                ->native(false)
                ->options([
                    PublishVisibilityStateEnum::published->value => __('capell-admin::table.page_status_published'),
                    PublishVisibilityStateEnum::draft->value => __('capell-admin::table.page_status_draft'),
                    PublishVisibilityStateEnum::scheduled->value => __('capell-admin::table.page_status_scheduled'),
                    PublishVisibilityStateEnum::expired->value => __('capell-admin::table.page_status_expired'),
                ])
                ->query(self::applyPublishStatusFilterQuery(...)),

            SelectFilter::make(self::AUTHOR_FILTER)
                ->label(__('capell-blog::list.columns.author'))
                ->searchable()
                ->preload()
                ->relationship(
                    name: 'author',
                    titleAttribute: 'name',
                    modifyQueryUsing: self::applyAuthorOptionsQuery(...),
                ),

            Filter::make(self::NEEDS_ATTENTION_FILTER)
                ->label(__('capell-blog::list.filters.needs_attention'))
                ->toggle()
                ->query(self::applyNeedsAttentionFilterQuery(...)),

            ...ListKit::addedFilters(ArticleResource::class),

            Filter::make('filter')
                ->columnSpan(['default' => 1, 'md' => 3])
                ->columns(['default' => 1, 'md' => 3])
                ->schema([
                    Select::make('language_id')
                        ->label(__('capell-admin::table.language'))
                        ->searchable()
                        ->preload()
                        ->options(self::getLanguageOptions(...))
                        ->getSearchResultsUsing(self::getLanguageSearchResults(...)),
                ])
                ->query(self::applyFilterQuery(...))
                ->indicateUsing(self::indicateFilter(...)),

            DateFilter::make('visible_from')
                ->label(__('capell-admin::form.publish_date')),

            TrashedFilter::make()
                ->native(false),
        ];
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    protected static function applyOrderedQuery(Builder $query): Builder
    {
        return $query->ordered();
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    protected static function applyEnabledOrderedQuery(Builder $query): Builder
    {
        return $query->enabled()->ordered();
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    protected static function applyBlueprintFilterQuery(Builder $query, ResourcePage|HasPageResource $livewire): Builder
    {
        return $query->enabled()
            ->pageType()
            ->adminResource($livewire::getResource()::getResourceName());
    }

    /**
     * @return array<array-key, mixed>
     */
    protected static function getLanguageOptions(HasTable $livewire): array
    {
        if (! $livewire->isTableLoaded()) {
            return [];
        }

        return self::getLanguageSearchResults($livewire);
    }

    /**
     * @param  Builder<Model>  $query
     * @param  array<array-key, mixed>  $data
     */
    protected static function applyFilterQuery(Builder $query, array $data): void
    {
        $languageId = $data['language_id'] ?? null;
        if ($languageId !== null && $languageId !== '') {
            $query->whereHas(
                'translations',
                fn (BuilderContract $query): BuilderContract => $query->where('language_id', (int) $languageId),
            );
        }

        $canonicalPageId = $data['canonical_page_id'] ?? null;
        if ($canonicalPageId !== null && $canonicalPageId !== '') {
            $query->where('meta->canonical_page_id', $canonicalPageId);
        }
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    protected static function indicateFilter(array $data): array
    {
        $indicators = [];

        if (isset($data['language_id']) && $data['language_id'] !== '') {
            /** @var class-string<Language> $model */
            $model = Language::class;

            $languageId = is_scalar($data['language_id']) ? (int) $data['language_id'] : null;

            $indicators['language_id'] = __(
                'capell-admin::filter.language',
                ['search' => $languageId !== null ? $model::query()->find($languageId, 'name')?->name : null],
            );
        }

        if (isset($data['canonical_page_id']) && $data['canonical_page_id'] !== '') {
            /** @var class-string<Article> $model */
            $model = Article::class;

            $canonicalPageName = $model::query()->where('id', $data['canonical_page_id'])->value('name');

            $indicators['canonical_page_id'] = __(
                'capell-admin::filter.canonical_page',
                ['search' => is_scalar($canonicalPageName) ? (string) $canonicalPageName : null],
            );
        }

        return $indicators;
    }

    /**
     * @return array<array-key, mixed>
     */
    protected static function getLanguageSearchResults(HasTable $livewire, ?string $search = null): array
    {
        /* @var class-string<Language> $model */
        $model = Language::class;

        // The "all" and "none" tabs are not sites, so they do not narrow the languages.
        $activeTabSiteId = $livewire instanceof ListRecords && is_numeric($livewire->activeTab) ? (int) $livewire->activeTab : null;

        $query = $model::query();

        if ($activeTabSiteId !== null) {
            $query->whereHas(
                'sites',
                fn (BuilderContract $query): BuilderContract => $query->where(TableName::resolve('sites') . '.id', $activeTabSiteId),
            );
        }

        if ($search !== null && $search !== '') {
            $query
                ->where('name', 'like', sprintf('%%%s%%', $search))
                ->orWhere('code', 'like', sprintf('%%%s%%', $search));
        }

        return $query
            ->ordered()
            ->get()
            ->pluck('name', 'id')
            ->all();
    }

    protected static function getTagsFilter(): SelectFilter
    {
        return SelectFilter::make(self::TAGS_FILTER)
            ->label(__('capell-blog::form.tags'))
            ->searchable()
            ->preload()
            ->relationship(
                name: 'tags',
                titleAttribute: 'name',
                modifyQueryUsing: self::modifyTagsFilterQuery(...),
            )
            ->query(self::applyTagsFilterQuery(...))
            ->indicateUsing(self::indicateTagsFilter(...));
    }

    /**
     * @param  Builder<Model>  $query
     */
    protected static function modifyTagsFilterQuery(Builder $query, HasTable $livewire): void
    {
        // Filament joins the tags to what they are on, then asks for each tag once. Tags hold JSON, which PostgreSQL
        // cannot compare for that, and the choices need neither.
        $query->getQuery()->distinct = false;
        resolve(RelationshipJoiner::class)->removeJoinForRelationship($query, (new Article)->tags());

        // The "all" and "none" tabs are not sites, so they do not narrow the tags.
        $siteId = $livewire instanceof ListRecords && is_numeric($livewire->activeTab) ? (int) $livewire->activeTab : null;

        self::scopeTagsToActor($query);

        if ($siteId === null) {
            $query->with('site')->orderBy('site_id');
        } else {
            $query->where(fn (Builder $builder): Builder => $builder->where('site_id', $siteId)->orWhereNull('site_id'));
            $query->whereHas('articles', fn (BuilderContract $builder): BuilderContract => $builder->where('site_id', $siteId));
        }

        $languageId = $livewire->getTableFilterState('filter')['language_id'] ?? null;
        if ($languageId === null) {
            return;
        }

        /** @var class-string<Language> $model */
        $model = Language::class;

        $languageId = is_scalar($languageId) ? (int) $languageId : null;
        $code = $languageId !== null ? $model::query()->find($languageId, 'code')?->code : null;
        if ($code !== null && $code !== '') {
            $name = SqlFragment::raw($query->getQuery()->getGrammar()->wrap('tags.name'));
            $translation = CapellDatabase::for($query->getModel())
                ->queryDialect()
                ->jsonExtract($name, '$.' . $code);
            new SqlFragment(
                $translation->sql . ' IS NOT NULL',
                $translation->bindings,
            )->applyWhere($query->getQuery());
        }
    }

    /**
     * @param  Builder<Model>  $query
     * @param  array<array-key, mixed>  $data
     * @return Builder<Model>
     */
    protected static function applyTagsFilterQuery(Builder $query, array $data): Builder
    {
        $value = $data['value'] ?? null;

        if (! $value) {
            return $query;
        }

        return $query->whereHas(
            'tags',
            fn (BuilderContract $builder): BuilderContract => $builder->where('tags.id', (int) $value),
        );
    }

    /**
     * @param  array<array-key, mixed>  $state
     * @return array<array-key, mixed>
     */
    protected static function indicateTagsFilter(array $state): array
    {
        $indicators = [];
        $value = $state['value'] ?? null;

        if (is_scalar($value) && $value !== '') {
            $indicators['tags'] = __(
                'capell-layout-builder::filter.tag',
                ['search' => is_scalar($value = Tag::query()->find((int) $value)?->getTranslation('name', app()->getLocale())) ? (string) $value : null],
            );
        }

        return $indicators;
    }

    protected static function excerptDescription(Article $record): ?string
    {
        $meta = $record->translation?->meta;
        $summary = is_array($meta) && is_scalar($meta['summary'] ?? null) ? trim((string) $meta['summary']) : '';

        return $summary === '' ? null : Str::limit($summary, 110);
    }

    protected static function publishedAt(Article $record): ?CarbonInterface
    {
        $state = $record->publishVisibilityState();

        return in_array($state, [PublishVisibilityStateEnum::published, PublishVisibilityStateEnum::expired], true)
            ? $record->visible_from
            : null;
    }

    /**
     * Tag chips that filter the list by that tag when clicked.
     */
    protected static function tagChips(Article $record): ?HtmlString
    {
        $tags = $record->getRelation('tags');
        if (! $tags instanceof EloquentCollection || $tags->isEmpty()) {
            return null;
        }

        $locale = app()->getLocale();
        $title = e((string) __('capell-blog::list.columns.filter_by_tag'));

        return new HtmlString('<div class="flex flex-wrap gap-1">' . $tags
            ->filter(fn (mixed $tag): bool => $tag instanceof Tag)
            ->map(fn (Tag $tag): string => sprintf(
                '<button type="button" wire:click="filterByTag(%d)" title="%s" class="fi-badge fi-color-gray rounded-md bg-gray-50 px-1.5 py-0.5 text-xs font-medium text-gray-700 ring-1 ring-gray-600/10 hover:bg-gray-100 dark:bg-gray-400/10 dark:text-gray-300">%s</button>',
                self::tagId($tag),
                $title,
                e(self::tagName($tag, $locale)),
            ))
            ->implode('') . '</div>');
    }

    protected static function tagId(Tag $tag): int
    {
        $key = $tag->getKey();

        return is_numeric($key) ? (int) $key : 0;
    }

    protected static function tagName(Tag $tag, string $locale): string
    {
        $name = $tag->getTranslation('name', $locale);

        return is_string($name) ? $name : '';
    }

    /**
     * @param  Builder<Article>  $query
     * @param  array<string, mixed>  $data
     * @return Builder<Article>
     */
    protected static function applyPublishStatusFilterQuery(Builder $query, array $data): Builder
    {
        $value = is_string($data['value'] ?? null) ? $data['value'] : null;

        return match (PublishVisibilityStateEnum::tryFrom((string) $value)) {
            PublishVisibilityStateEnum::draft => $query->draft(),
            PublishVisibilityStateEnum::scheduled => $query->scheduled(),
            PublishVisibilityStateEnum::expired => $query->expired(),
            PublishVisibilityStateEnum::published => $query->published(),
            default => $query,
        };
    }

    /**
     * @param  Builder<Article>  $query
     * @param  array<string, mixed>  $data
     * @return Builder<Article>
     */
    protected static function applyNeedsAttentionFilterQuery(Builder $query, array $data): Builder
    {
        return ($data['isActive'] ?? false) ? ApplyArticleNeedsAttentionScopeAction::run($query) : $query;
    }

    /**
     * Only offer people who have written at least one article.
     *
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    protected static function applyAuthorOptionsQuery(Builder $query): Builder
    {
        return $query->whereIn(
            $query->getModel()->getQualifiedKeyName(),
            SiteAccess::current()->query(Article::class)->withTrashed()->whereNotNull('author_id')->select('author_id'),
        );
    }

    /**
     * Tags with no site are shared; a site-bound tag is offered only to someone who can see its site.
     *
     * @template TQuery of Builder<Model>|Builder<Tag>
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    protected static function scopeTagsToActor(Builder $query): Builder
    {
        $siteIds = SiteAccess::current()->allowedSiteIds();

        if ($siteIds === null) {
            return $query;
        }

        return $query->where(fn (Builder $builder): Builder => $builder->whereNull('site_id')->orWhereIn('site_id', $siteIds));
    }

    protected static function updateTagsBulkAction(): BulkAction
    {
        return BulkAction::make('updateTags')
            ->label(__('capell-blog::list.bulk_tags.label'))
            ->icon('heroicon-o-tag')
            ->modalHeading(__('capell-blog::list.bulk_tags.heading'))
            ->modalDescription(__('capell-blog::list.bulk_tags.description'))
            ->modalSubmitActionLabel(__('capell-blog::list.bulk_tags.submit'))
            ->schema([
                Radio::make('mode')
                    ->label(__('capell-blog::list.bulk_tags.mode'))
                    ->options([
                        UpdateArticleTagsAction::ADD => __('capell-blog::list.bulk_tags.add'),
                        UpdateArticleTagsAction::REMOVE => __('capell-blog::list.bulk_tags.remove'),
                    ])
                    ->default(UpdateArticleTagsAction::ADD)
                    ->required(),
                Select::make('tag_ids')
                    ->label(__('capell-blog::form.tags'))
                    ->multiple()
                    ->searchable()
                    ->preload()
                    ->options(self::bulkTagOptions(...))
                    ->required(),
            ])
            ->action(self::applyBulkTags(...))
            ->deselectRecordsAfterCompletion();
    }

    /**
     * @return array<int, string>
     */
    protected static function bulkTagOptions(): array
    {
        $locale = app()->getLocale();

        return self::scopeTagsToActor(Tag::query())
            ->get()
            ->mapWithKeys(fn (Tag $tag): array => [self::tagId($tag) => self::tagName($tag, $locale)])
            ->sort()
            ->all();
    }

    /**
     * @param  EloquentCollection<int, Model>|Collection<int, Model>  $records
     * @param  array<string, mixed>  $data
     */
    protected static function applyBulkTags(EloquentCollection|Collection $records, array $data): void
    {
        $tagIds = is_array($data['tag_ids'] ?? null) ? $data['tag_ids'] : [];
        $mode = ($data['mode'] ?? null) === UpdateArticleTagsAction::REMOVE ? UpdateArticleTagsAction::REMOVE : UpdateArticleTagsAction::ADD;

        // Tags put an article on public tag pages, so on one visitors see they need the publish right.
        $articles = $records->filter(fn (Model $record): bool => $record instanceof Article
            && Gate::allows('update', $record)
            && ! PageReviewGuard::requiresReview(auth()->user(), $record));
        $count = UpdateArticleTagsAction::run($articles, $tagIds, $mode);

        Notification::make()
            ->success()
            ->title(trans_choice('capell-blog::list.bulk_tags.done', $count, ['count' => $count]))
            ->send();
    }

    /** An account with no assigned site sees no articles at all; say why instead of offering to write the first one. */
    private static function hasNoAssignedSite(): bool
    {
        return SiteAccess::current()->allowedSiteIds() === [];
    }
}
