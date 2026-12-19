<?php

declare(strict_types=1);

namespace Capell\Blog\Filament\Resources\Articles\Pages;

use Capell\Admin\Enums\ResourceEnum as AdminResourceEnum;
use Capell\Admin\Filament\Actions\ImportHeaderAction;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Admin\Support\Schemas\AdminSchemaExtensionPipeline;
use Capell\Blog\Actions\QuickCreateArticleAction;
use Capell\Blog\Actions\ResolveArticleCreateSiteAction;
use Capell\Blog\Actions\ResolveEligibleArticleBlueprintAction;
use Capell\Blog\Enums\ResourceEnum;
use Capell\Blog\Filament\Resources\Articles\ArticleResource;
use Capell\Blog\Filament\Resources\Articles\Tables\ArticlePagesTable;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\SiteAccess;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\Width;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Validation\ValidationException;
use Override;

class ListArticles extends ListPages
{
    // Articles live in their own table, so the site tab badges count the
    // site's articles rather than its pages.
    protected string $siteRelation = 'articles';

    #[Override]
    public static function getResource(): string
    {
        return AdminSurfaceLookup::resourceIfRegistered(AdminResourceEnum::Page, strtolower(ResourceEnum::Article->name))
            ?? ArticleResource::class;
    }

    /**
     * New article opens a short form: a title and an optional summary, with the site, language
     * and blueprint only when there is a choice. The article is created as a draft with its SEO
     * filled from them, and its editor opens straight after.
     */
    public function newArticleAction(): Action
    {
        $resolver = resolve(ResolveEligibleArticleBlueprintAction::class);
        $choices = $resolver->query()->pluck('name', 'id')->map(static fn (mixed $name): string => is_string($name) ? $name : '');
        $resource = static::getResource();

        return Action::make('create')
            ->label(__('capell-blog::generic.new_article'))
            ->icon('heroicon-o-document-plus')
            ->visible(fn (): bool => $resource::canCreate())
            ->disabled($choices->isEmpty())
            ->tooltip($choices->isEmpty() ? (string) __('capell-blog::generic.article_blueprint_unavailable') : null)
            ->modalWidth(Width::Medium)
            ->modalHeading(__('capell-blog::generic.new_article'))
            ->modalDescription(__('capell-blog::generic.quick_create_article_description'))
            ->modalSubmitActionLabel(__('capell-admin::button.create'))
            ->fillForm(fn (): array => $this->quickCreateArticleDefaults($choices->keys()->first()))
            ->schema(fn (): array => $this->quickCreateArticleFields($choices->all()))
            ->action(function (array $data, Action $action) use ($resource): void {
                abort_unless($resource::canCreate(), 403);

                try {
                    $article = QuickCreateArticleAction::run(
                        title: (string) $data['title'],
                        summary: is_string($data['summary'] ?? null) ? $data['summary'] : null,
                        siteId: (int) $data['site_id'],
                        languageId: (int) $data['language_id'],
                        blueprintId: filled($data['blueprint_id'] ?? null) ? (int) $data['blueprint_id'] : null,
                    );
                } catch (ValidationException $validationException) {
                    $reason = collect($validationException->errors())->flatten()->first();

                    Notification::make()
                        ->danger()
                        ->title(__('capell-blog::generic.quick_create_article_failed'))
                        ->body(is_string($reason) ? $reason : null)
                        ->send();

                    $action->halt();

                    return;
                }

                Notification::make()
                    ->success()
                    ->title(__('capell-blog::generic.article_created', ['title' => $article->name]))
                    ->send();

                $this->redirect($resource::getUrl('edit', ['record' => $article]));
            });
    }

    /**
     * Clicking a tag chip in a row narrows the list to that tag.
     */
    public function filterByTag(int $tagId): void
    {
        $filters = $this->tableFilters ?? [];
        $filters[ArticlePagesTable::TAGS_FILTER] = ['value' => (string) $tagId];
        $this->tableFilters = $filters;
        $this->updatedTableFilters();
    }

    /** @return array<string, int|null> */
    #[Override]
    public function getHeaderWidgetsColumns(): int|array
    {
        return ['default' => 1, 'lg' => 2];
    }

    #[Override]
    public function getSubheading(): string|Htmlable|null
    {
        return __('capell-blog::generic.articles_info');
    }

    /**
     * The article resource's own widgets, setup alerts first, without the page status tiles
     * the Pages list adds: those count pages, and the article tiles replace them.
     */
    #[Override]
    protected function getHeaderWidgets(): array
    {
        return static::getResource()::getWidgets();
    }

    #[Override]
    protected function getActions(): array
    {
        return [
            $this->newArticleAction(),
            ImportHeaderAction::make(static::class),
            ...resolve(AdminSchemaExtensionPipeline::class)->resourceHeaderActions(static::class),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function quickCreateArticleDefaults(mixed $firstBlueprintId): array
    {
        try {
            $site = ResolveArticleCreateSiteAction::run(is_numeric($this->activeTab) ? $this->activeTab : null);
        } catch (AuthorizationException) {
            // No site this person can write to: the list's site-missing alert already says so.
            $site = null;
        }

        return [
            'site_id' => $site?->getKey(),
            'language_id' => $site?->language_id,
            // The default blueprint, or the first one when several are enabled and none is the default.
            'blueprint_id' => rescue(fn (): mixed => ResolveEligibleArticleBlueprintAction::run()->getKey(), $firstBlueprintId, report: false),
        ];
    }

    /**
     * @param  array<int|string, string>  $blueprints
     * @return array<int, Component>
     */
    private function quickCreateArticleFields(array $blueprints): array
    {
        $sites = SiteAccess::current()->query(Site::class)->with('languages')->get();

        return [
            TextInput::make('title')
                ->label(__('capell-blog::generic.article_title'))
                ->required()
                ->maxLength(255)
                ->autofocus(),
            Textarea::make('summary')
                ->label(__('capell-blog::generic.article_summary'))
                ->helperText(__('capell-blog::generic.article_summary_helper'))
                ->rows(3)
                ->maxLength(1000),
            Select::make('site_id')
                ->label(__('capell-admin::form.site'))
                ->options($sites->mapWithKeys(static fn (Site $site): array => [$site->id => (string) $site->name])->all())
                ->required()
                ->live()
                ->afterStateUpdated(fn (Set $set, mixed $state): mixed => $set('language_id', $sites->firstWhere('id', $state)?->language_id))
                ->visible($sites->count() > 1)
                ->dehydratedWhenHidden(),
            Select::make('language_id')
                ->label(__('capell-admin::form.language'))
                ->options(fn (Get $get): array => $sites->firstWhere('id', $get('site_id'))?->languages
                    ->mapWithKeys(static fn (Language $language): array => [$language->id => (string) $language->name])
                    ->all() ?? [])
                ->required()
                ->visible(fn (Get $get): bool => ($sites->firstWhere('id', $get('site_id'))?->languages->count() ?? 0) > 1)
                ->dehydratedWhenHidden(),
            Select::make('blueprint_id')
                ->label(__('capell-admin::table.blueprint'))
                ->options($blueprints)
                ->required()
                ->visible(count($blueprints) > 1)
                ->dehydratedWhenHidden(),
        ];
    }
}
