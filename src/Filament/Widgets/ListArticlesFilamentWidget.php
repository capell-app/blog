<?php

declare(strict_types=1);

namespace Capell\Blog\Filament\Widgets;

use BezhanSalleh\FilamentShield\Traits\HasWidgetShield;
use Capell\Admin\Filament\Components\Tables\Actions\VisitUrlAction;
use Capell\Admin\Filament\Components\Tables\Columns\DateColumn;
use Capell\Admin\Filament\Components\Tables\Columns\Page\PageNameColumn;
use Capell\Admin\Filament\Resources\Sites\SiteResource;
use Capell\Admin\Policies\Concerns\ResolvesShieldPermission;
use Capell\Admin\Support\Loader\SiteLoader;
use Capell\Admin\Support\Permissions\CapellAbility;
use Capell\Blog\Actions\ApplyPreferredLanguageOrderAction;
use Capell\Blog\Filament\Resources\Articles\ArticleResource;
use Capell\Blog\Models\Article;
use Capell\Core\Actions\GetEditPageResourceUrlAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\SiteAccess;
use Filament\Actions\Action;
use Filament\Support\Enums\Alignment;
use Filament\Tables\Columns\Layout\Split;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;
use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Override;

class ListArticlesFilamentWidget extends BaseWidget
{
    use HasWidgetShield {
        HasWidgetShield::canView as shieldCanView;
    }
    use ResolvesShieldPermission;

    /** @var int|string|array<string, int|null> */
    protected int|string|array $columnSpan = ['md' => 1];

    protected static ?int $sort = 5;

    /**
     * Shield asks the signed-in person's own roles, which in an application's own panel are the application's.
     *
     * The widget lists articles and links to them, so its own right is not enough: the person must also be allowed to
     * open the list of articles. Shield knows no right for a widget that is on none of the panel's dashboards, and
     * then allows everybody.
     */
    public static function canView(): bool
    {
        $holdsItsRight = InstallMode::isEmbedded()
            ? CapellAbility::allows(self::permission('view', class_basename(static::class)))
            : static::shieldCanView();

        return $holdsItsRight && ArticleResource::canViewAny();
    }

    /**
     * @return Builder<Model>
     */
    public function getFilteredTableQuery(): Builder
    {
        $query = parent::getFilteredTableQuery();

        throw_unless($query instanceof Builder, LogicException::class, 'List articles widget requires a table query.');

        $languageId = $this->getTableFilterState('filter')['language_id'] ?? null;
        if ($languageId === null || $languageId === '') {
            return $query;
        }

        if (! is_numeric($languageId)) {
            return $query;
        }

        $languageId = (int) $languageId;

        return $query->with([
            'translations' => fn (BuilderContract $query): BuilderContract => ApplyPreferredLanguageOrderAction::run($query, $languageId),
            'url' => fn (BuilderContract $query): BuilderContract => ApplyPreferredLanguageOrderAction::run($query, $languageId),
        ]);
    }

    #[Override]
    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => SiteAccess::current()->query(Article::class)->with([
                'author',
                'editor',
                'site.siteDomains',
                'translations.language',
                'type',
                'blueprint',
                'pageUrl.siteDomain',
            ]))
            ->searchable(false)
            ->heading($this->tableHeading())
            ->columns($this->tableColumns())
            ->queryStringIdentifier('articles')
            ->filtersFormColumns(2)
            ->paginationPageOptions([5])
            ->recordUrl(fn (Pageable $record): ?string => GetEditPageResourceUrlAction::run($record))
            ->headerActions([
                Action::make('view-all')
                    ->label(__('capell-admin::button.view_all'))
                    ->button()
                    ->color('gray')
                    ->url(ArticleResource::getUrl()),
            ])
            ->recordActions([
                VisitUrlAction::make()
                    ->iconButton(),
            ])
            ->tap(function (Table $table): Table {
                $sitesCount = Site::query()->count();

                if ($sitesCount === 0) {
                    return $table->emptyStateHeading(__('capell-admin::generic.no_sites'))
                        ->emptyStateDescription(__('capell-admin::generic.no_sites_description'))
                        ->emptyStateIcon('heroicon-o-globe-alt')
                        ->emptyStateActions([
                            Action::make('createSite')
                                ->label(__('capell-admin::button.create_site'))
                                ->link()
                                ->url(SiteResource::getUrl('create')),
                        ]);
                }

                return $table;
            });
    }

    /**
     * @return array<int, mixed>
     */
    protected function tableColumns(): array
    {
        return [
            Split::make([
                PageNameColumn::make('name')
                    ->withTypeIcon()
                    ->size(null)
                    ->children(false)
                    ->toggleable(false)
                    ->ancestors(false),
                Stack::make([
                    TextColumn::make('site.name')
                        ->label(__('capell-admin::table.site'))
                        ->visible(fn (): bool => SiteLoader::getTotalSites() > 1)
                        ->toggleable(false),
                    DateColumn::make('updated_at')
                        ->sortable(false)
                        ->toggleable(false)
                        ->since()
                        ->dateTimeTooltip(),
                ])
                    ->alignment(Alignment::End)
                    ->space(1)
                    ->grow(false),
            ]),
        ];
    }

    protected function tableHeading(): string
    {
        return __('capell-admin::heading.latest_pages');
    }

    /**
     * @param  Builder<Model>  $query
     * @return CursorPaginator<array-key, mixed>
     */
    protected function paginateTableQuery(Builder $query): CursorPaginator
    {
        $recordsPerPage = $this->getTableRecordsPerPage();

        return $query->cursorPaginate(
            perPage: $recordsPerPage === 'all' ? $query->count() : (int) $recordsPerPage,
            cursorName: (in_array($this->getTable()->getQueryStringIdentifier(), [null, '', '0'], true) ? 'list-articles' : $this->getTable()->getQueryStringIdentifier()) . '_cursor',
        );
    }
}
