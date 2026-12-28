<?php

declare(strict_types=1);

namespace Capell\Blog\Filament\Configurators\Articles;

use Capell\Admin\Filament\Components\Forms\FixedWidthSidebar;
use Capell\Admin\Filament\Components\Forms\ImageSourcePicker;
use Capell\Admin\Filament\Components\Forms\MediaLibraryFileUpload;
use Capell\Admin\Filament\Components\Forms\Page\LayoutSelect;
use Capell\Admin\Filament\Components\Forms\Page\SettingsSchema;
use Capell\Admin\Filament\Components\Forms\Page\SiteSelect;
use Capell\Admin\Filament\Components\Forms\PublishDatesGrid;
use Capell\Admin\Filament\Components\Forms\PublishSchema;
use Capell\Admin\Filament\Configurators\Pages\DefaultPageConfigurator;
use Capell\Admin\Filament\Livewire\PublishStatusPanel;
use Capell\Admin\Filament\Resources\Pages\RelationManagers\UrlsRelationManager;
use Capell\Admin\Support\Users\SiteUserVisibility;
use Capell\Blog\Actions\BuildArticleReadinessAction;
use Capell\Blog\Actions\BuildArticleSocialPreviewAction;
use Capell\Blog\Actions\CalculateArticleReadingTimeAction;
use Capell\Blog\Filament\Components\Forms\Article\Tab\SettingsTab;
use Capell\Blog\Filament\Components\Forms\Article\TagsInput;
use Capell\Blog\Filament\Resources\Articles\ArticleResource;
use Capell\Blog\Models\Article;
use Capell\Blog\Support\Loader\BlogLoader;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\SiteAccess;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use Override;

class ArticlePageConfigurator extends DefaultPageConfigurator
{
    protected bool $hasCreatePageSchema = false;

    #[Override]
    public static function relationManagers(Model $record): array
    {
        return [
            UrlsRelationManager::class,
        ];
    }

    protected static function modifyParentQueryUsing(Schema $configurator): Closure
    {
        return function (Builder $query) use ($configurator) {
            /** @var class-string<Site> $model */
            $model = Site::class;
            $rawState = $configurator->getRawState();
            $state = $rawState instanceof Arrayable ? $rawState->toArray() : $rawState;
            $siteId = is_array($state) && is_scalar($state['site_id'] ?? null)
                ? (int) $state['site_id']
                : null;

            $site = $siteId !== null ? $model::query()->find($siteId) : null;

            $blogPage = $site !== null ? BlogLoader::getBlogPage($site) : null;

            $query = $query->adminResource(
                ArticleResource::getResourceName(),
            );

            if (! $blogPage instanceof Page) {
                return $query;
            }

            return $query->orWhereKey($blogPage->getKey());
        };
    }

    protected static function readinessLabel(string $key): string
    {
        return (string) match ($key) {
            'featured_image' => __('capell-blog::list.editor.items.featured_image'),
            'excerpt' => __('capell-blog::list.editor.items.excerpt'),
            'seo_description' => __('capell-blog::list.editor.items.seo_description'),
            default => $key,
        };
    }

    /**
     * The people an editor may credit: those they can see in the Users list,
     * plus the article's current author so an existing byline stays readable
     * and can be saved unchanged. Filament also validates the chosen key
     * against this query, so it is the permission check as well as the list.
     *
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    protected static function authorOptionsQuery(Builder $query, mixed $record): Builder
    {
        $actor = auth()->user();
        $currentAuthorId = $record instanceof Article ? $record->getAttribute('author_id') : null;

        if (blank($currentAuthorId) || SiteAccess::forActor($actor)->isGlobal()) {
            return SiteUserVisibility::scope($query, $actor);
        }

        return $query->where(static fn (Builder $users): Builder => SiteUserVisibility::scope($users, $actor)->orWhereKey($currentAuthorId));
    }

    #[Override]
    protected function getEditFormSchema(Schema $configurator): array
    {
        return [
            FixedWidthSidebar::make()
                ->mainSchema([
                    $this->getTranslationFormSchema($configurator),
                ])
                ->sidebarSchema(
                    [
                        ...$this->articlePublishPanel($configurator),
                        $this->articleSection($configurator),
                        ...SettingsSchema::make(
                            $configurator,
                            components: [
                                TagsInput::make('tags'),
                            ],
                            pageGroup: $this->articleResourceName(),
                            modifyParentQueryUsing: static::modifyParentQueryUsing($configurator),
                            withParent: false,
                            withType: false,
                        ),
                        $this->scratchDraftPanel($configurator),
                    ],
                    contained: true,
                ),
            Tabs::make()
                ->columnSpanFull()
                ->tabs($this->getTabs($configurator)),
        ];
    }

    #[Override]
    protected function getTabs(Schema $configurator): array
    {
        return $this->resolvePageTabs($configurator, [
            SettingsTab::make($configurator),
        ]);
    }

    #[Override]
    protected function getEditOptionFormSchema(Schema $configurator): array
    {
        return [
            $this->getTranslationFormSchema($configurator),
            Section::make(__('capell-admin::generic.settings'))
                ->compact()
                ->icon(Heroicon::OutlinedCog6Tooth)
                ->schema([
                    ...SettingsSchema::make(
                        $configurator,
                        components: [
                            TagsInput::make('tags'),
                            MediaLibraryFileUpload::make('image'),
                        ],
                        pageGroup: $this->articleResourceName(),
                        modifyParentQueryUsing: static::modifyParentQueryUsing($configurator),
                        withParent: false,
                        withType: false,
                    ),
                    // The editOption quick-edit modal can't host the full Livewire
                    // panel cleanly, so keep a slim inline publish-date field here.
                    PublishDatesGrid::getVisibleFromField(),
                ]),
        ];
    }

    /**
     * The shared WordPress-style publish panel, pinned to the top of the article
     * editor sidebar. Edit only — on create there is no record to act on yet, so
     * the slim inline publish-date field in PublishSchema covers that case.
     *
     * @return array<int, Livewire>
     */
    protected function articlePublishPanel(Schema $configurator): array
    {
        $record = $configurator->getRecord();

        if ($configurator->getOperation() !== 'edit' || ! $record instanceof Article) {
            return [];
        }

        $key = $record->getKey();

        return [
            Livewire::make(PublishStatusPanel::class, [
                'recordClass' => Article::class,
                'recordId' => is_scalar($key) ? (int) $key : 0,
            ])
                // An article in the bin has nothing to publish: it is restored first. The panel does not find it.
                ->visible(static fn (): bool => ! $record->trashed()),
        ];
    }

    /**
     * The blog-shaped part of the sidebar: who wrote it, its featured image
     * and a non-blocking checklist of what readers and search engines see.
     */
    protected function articleSection(Schema $configurator): Section
    {
        $record = $configurator->getRecord();

        return Section::make(__('capell-blog::list.editor.heading'))
            ->compact()
            ->icon(Heroicon::OutlinedNewspaper)
            ->schema([
                Select::make('author_id')
                    ->label(__('capell-blog::list.columns.author'))
                    ->helperText(__('capell-blog::list.editor.author_hint'))
                    ->relationship(
                        name: 'author',
                        titleAttribute: 'name',
                        modifyQueryUsing: static fn (Builder $query): Builder => self::authorOptionsQuery($query, $record),
                    )
                    ->searchable()
                    ->preload()
                    ->default(static fn (): int|string|null => auth()->id()),
                TextEntry::make('article_length')
                    ->label(__('capell-blog::list.editor.length'))
                    ->visible($record instanceof Article)
                    ->state(fn (): string => $record instanceof Article ? $this->lengthSummary($record) : ''),
                ImageSourcePicker::make('image')
                    ->sourceStatePath('meta.image_source'),
                ViewEntry::make('social_preview')
                    ->hiddenLabel()
                    ->visible($record instanceof Article)
                    ->view('capell-blog::filament.resources.articles.social-preview')
                    ->viewData(['card' => $record instanceof Article ? BuildArticleSocialPreviewAction::run($record) : []]),
                TextEntry::make('ready_to_publish')
                    ->label(__('capell-blog::list.editor.checklist'))
                    ->helperText(__('capell-blog::list.editor.checklist_hint'))
                    ->visible($record instanceof Article)
                    ->state(fn (): ?HtmlString => $record instanceof Article ? $this->readinessChecklist($record) : null),
            ]);
    }

    /** The stored word count and reading time, worked out now for an article saved before they were stored. */
    protected function lengthSummary(Article $article): string
    {
        $meta = is_array($article->meta) ? $article->meta : [];
        $words = $meta['word_count'] ?? null;
        $minutes = $meta['reading_minutes'] ?? null;

        if (! is_int($words) || ! is_int($minutes)) {
            ['words' => $words, 'minutes' => $minutes] = CalculateArticleReadingTimeAction::run($article);
        }

        if ($words === 0) {
            return (string) __('capell-blog::list.editor.no_text');
        }

        return (string) __('capell-blog::list.editor.length_value', [
            'words' => trans_choice('capell-blog::list.editor.words', $words, ['count' => number_format($words)]),
            'minutes' => __('capell-blog::list.editor.reading_time', ['count' => $minutes]),
        ]);
    }

    protected function readinessChecklist(Article $article): HtmlString
    {
        $items = collect(BuildArticleReadinessAction::run($article))
            ->map(fn (bool $done, string $key): string => sprintf(
                '<li class="flex items-center gap-1.5"><span aria-hidden="true" class="%s">%s</span><span>%s</span><span class="sr-only">%s</span></li>',
                $done ? 'text-success-600 dark:text-success-400' : 'text-warning-600 dark:text-warning-400',
                $done ? '&#10003;' : '&#9675;',
                e((string) self::readinessLabel($key)),
                e((string) ($done ? __('capell-blog::list.editor.done') : __('capell-blog::list.editor.missing'))),
            ))
            ->implode('');

        return new HtmlString('<ul class="space-y-1 text-sm" data-article-checklist>' . $items . '</ul>');
    }

    #[Override]
    protected function getCreateExtraFor(Schema $configurator): array
    {
        return [
            SiteSelect::make(),
            LayoutSelect::make('layout_id')
                ->reactive(),
            TagsInput::make('tags'),
            PublishSchema::make($configurator),
        ];
    }

    private function articleResourceName(): string
    {
        return ArticleResource::getResourceName();
    }
}
