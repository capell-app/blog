<?php

declare(strict_types=1);

namespace Capell\Blog\Providers;

use Capell\Blog\Actions\AssignExampleArticleImageAction;
use Capell\Blog\Actions\ClearBlogContentCacheAction;
use Capell\Blog\Actions\ClearBlogTagCacheAction;
use Capell\Blog\Actions\ClearMergedTagCacheAction;
use Capell\Blog\Actions\PrepareBlogFooterRenderDataAction;
use Capell\Blog\Actions\SanitizeBlogHtmlAction;
use Capell\Blog\Bridges\PublishingStudio\BlogPublishingStudioBridge;
use Capell\Blog\Bridges\SiteDiscovery\BlogPublicUrlContributor;
use Capell\Blog\Enums\LivewirePageComponentEnum;
use Capell\Blog\Enums\WidgetComponentEnum;
use Capell\Blog\Http\Controllers\BlogFeedController;
use Capell\Blog\Http\Controllers\BlogTagFeedController;
use Capell\Blog\Listeners\ArticleTranslationSavedListener;
use Capell\Blog\Listeners\MoveArticlesWithBlogPage;
use Capell\Blog\Models\Article;
use Capell\Blog\Policies\ArticlePolicy;
use Capell\Blog\Support\BlogFrontendRuntimeManifestContributor;
use Capell\Blog\Support\BlogModelRegistrar;
use Capell\Blog\Support\BlogSidebarWidgetContributor;
use Capell\Blog\Support\History\ArticleStateSerializer;
use Capell\Blog\Support\Publishing\ScheduledArticlePublicationSweep;
use Capell\ContentSections\Models\Section;
use Capell\Core\Actions\RegisterBlazeOptimizedViewsAction;
use Capell\Core\Data\PageTypeData;
use Capell\Core\Data\RenderableDefinitionData;
use Capell\Core\Data\VendorAssetData;
use Capell\Core\Enums\RenderableTypeEnum;
use Capell\Core\Events\PageUrlsRewritten;
use Capell\Core\EventSourcing\Aggregates\PageAggregate;
use Capell\Core\EventSourcing\Rollback\RollbackValidatorRegistry;
use Capell\Core\EventSourcing\Rollback\Validators\PageReferentialIntegrityRollbackValidator;
use Capell\Core\EventSourcing\Rollback\Validators\PageUrlUniquenessRollbackValidator;
use Capell\Core\EventSourcing\Support\EventSourcedRegistry;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Cache\CacheDependencyRegistry;
use Capell\Core\Support\Packages\AbstractPackageServiceProvider;
use Capell\Core\Support\Publishing\ScheduledPublicationRegistry;
use Capell\Core\Support\Renderables\RenderableRegistry;
use Capell\DiscoveryFoundation\Contracts\PublicUrlContributor;
use Capell\Frontend\Contracts\FrontendRuntimeManifestContributor;
use Capell\Frontend\Events\FrontendRenderPreparing;
use Capell\HtmlCache\Support\Cache\HtmlCacheWatchedModels;
use Capell\LayoutBuilder\Contracts\LayoutSidebarWidgetContributor;
use Capell\LayoutBuilder\Enums\WidgetGeneralFieldEnum;
use Capell\LayoutBuilder\Support\PublicPageText\PageTextWidgetRegistry;
use Capell\LayoutBuilder\Support\Widgets\WidgetPickerCopyRegistry;
use Capell\Tags\Models\Tag;
use Capell\Tags\Support\TagModelRegistrar;
use Composer\InstalledVersions;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Foundation\Console\AboutCommand;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Livewire\Livewire;
use Override;
use Spatie\LaravelPackageTools\Package;
use Spatie\MediaLibrary\MediaCollections\Events\MediaHasBeenAddedEvent;

final class BlogServiceProvider extends AbstractPackageServiceProvider
{
    private const string LAYOUT_SIDEBAR_ELEMENT_CONTRIBUTOR = LayoutSidebarWidgetContributor::class;

    private const string PUBLIC_URL_CONTRIBUTOR = PublicUrlContributor::class;

    public static string $name = 'capell-blog';

    public static string $packageName = 'capell-app/blog';

    #[Override]
    public function configurePackage(Package $package): void
    {
        $package
            ->name(self::$name)
            ->hasViews(self::$name)
            ->hasTranslations();
    }

    #[Override]
    public function registeringPackage(): void
    {
        $this->app->register(AdminServiceProvider::class);

        parent::registeringPackage();
        $this->app->register(ConsoleServiceProvider::class);

        if (interface_exists(self::LAYOUT_SIDEBAR_ELEMENT_CONTRIBUTOR)) {
            $this->app->tag([BlogSidebarWidgetContributor::class], self::LAYOUT_SIDEBAR_ELEMENT_CONTRIBUTOR::TAG);
        }

    }

    #[Override]
    protected function isPackageInstalled(): bool
    {
        return CapellCore::getPackage(self::$packageName)->isInstalled();
    }

    #[Override]
    protected function bootInstalledRuntime(): void
    {
        $this->registerFeedRoutes();

        $this
            ->registerRelationships()
            ->registerModels()
            ->registerVersionHistory()
            ->registerPolicies()
            ->registerModelRelations()
            ->registerAboutCommand()
            ->registerPackageAssets()
            ->registerBlazeComponents()
            ->registerSafeHtmlDirective()
            ->registerBladeComponents()
            ->registerPageRenderables()
            ->registerWidgetRenderables()
            ->registerPackageLivewireComponents()
            ->registerTypes()
            ->registerPublicUrlContributors()
            ->registerEditorialCalendarContributors()
            ->registerFrontendRuntimeManifestContributors()
            ->registerFrontendRenderPreparation()
            ->registerCacheInvalidationDependencies()
            ->registerAuthorCacheInvalidation()
            ->registerTranslationEvents()
            ->registerTagCacheEvents()
            ->registerArticleMediaCacheEvents()
            ->registerScheduledArticlePublication()
            ->registerPublishingStudio();

    }

    private function registerFeedRoutes(): void
    {
        Route::get('/blog/feed.xml', [BlogFeedController::class, '__invoke'])
            ->defaults('format', 'xml')
            ->name('capell.blog.feed.xml');

        Route::get('/blog/feed.rss', [BlogFeedController::class, '__invoke'])
            ->defaults('format', 'rss')
            ->name('capell.blog.feed.rss');

        Route::get('/blog/feed.atom', [BlogFeedController::class, '__invoke'])
            ->defaults('format', 'atom')
            ->name('capell.blog.feed.atom');

        Route::get('/blog/tag/{slug}/feed.xml', [BlogTagFeedController::class, '__invoke'])
            ->defaults('format', 'xml')
            ->name('capell.blog.tag.feed.xml');

        Route::get('/blog/tag/{slug}/feed.rss', [BlogTagFeedController::class, '__invoke'])
            ->defaults('format', 'rss')
            ->name('capell.blog.tag.feed.rss');

        Route::get('/blog/tag/{slug}/feed.atom', [BlogTagFeedController::class, '__invoke'])
            ->defaults('format', 'atom')
            ->name('capell.blog.tag.feed.atom');

    }

    private function registerPackageAssets(): self
    {
        CapellCore::registerVendorAsset(
            VendorAssetData::tailwindSource('resources/views/**/*.blade.php', self::$packageName),
        );

        $this->publishes([
            dirname(__DIR__, 2) . '/publishes/demo-media' => public_path(AssignExampleArticleImageAction::PUBLIC_PATH),
        ], AssignExampleArticleImageAction::PUBLISH_TAG);

        return $this;
    }

    private function registerModels(): self
    {
        if (in_array(Article::class, CapellCore::getModels(), true)) {
            return $this;
        }

        BlogModelRegistrar::register();

        return $this;
    }

    /** Each save of an article records a version, shown under History in the editor and restored from there. */
    private function registerVersionHistory(): self
    {
        $this->app->make(EventSourcedRegistry::class)->register(Article::class, PageAggregate::class, ArticleStateSerializer::class);

        $validators = $this->app->make(RollbackValidatorRegistry::class);
        $validators->register(Article::class, PageUrlUniquenessRollbackValidator::class);
        $validators->register(Article::class, PageReferentialIntegrityRollbackValidator::class);

        return $this;
    }

    private function registerPolicies(): self
    {
        Gate::policy(Article::class, ArticlePolicy::class);

        return $this;
    }

    private function registerModelRelations(): self
    {
        TagModelRegistrar::registerTaggable(Article::class, inverseRelation: 'articles');
        TagModelRegistrar::registerTaggable(Page::class);
        TagModelRegistrar::registerTaggable(Section::class);

        return $this;
    }

    private function registerBladeComponents(): self
    {
        Blade::componentNamespace('Capell\\Blog\\View\\Components', 'capell-blog');
        Blade::anonymousComponentNamespace('Capell\\Blog\\View\\Components');

        return $this;
    }

    private function registerSafeHtmlDirective(): self
    {
        Blade::directive(
            'safeBlogHtml',
            static fn (string $expression): string => sprintf('<?php echo \\%s::run(%s); ?>', SanitizeBlogHtmlAction::class, $expression),
        );

        return $this;
    }

    private function registerBlazeComponents(): self
    {
        RegisterBlazeOptimizedViewsAction::run(__DIR__ . '/../../resources/views/components');

        return $this;
    }

    private function registerPackageLivewireComponents(): self
    {
        if ($this->isLivewireV3()) {
            foreach (LivewirePageComponentEnum::getComponents() as $name => $component) {
                if (! $component) {
                    continue;
                }

                Livewire::component($name, $component);
            }
        } else {
            Livewire::addNamespace(
                namespace: 'capell-blog',
                classNamespace: 'Capell\\Blog\\Livewire',
                classPath: __DIR__ . '/../Livewire',
                classViewPath: __DIR__ . '/../../resources/views/livewire',
            );
        }

        return $this;
    }

    private function registerPageRenderables(): self
    {
        $registry = resolve(RenderableRegistry::class);

        foreach (LivewirePageComponentEnum::cases() as $pageComponent) {
            $livewireComponent = $pageComponent->getComponent();
            if ($livewireComponent === null) {
                continue;
            }

            if ($livewireComponent === '') {
                continue;
            }

            $registry->register(new RenderableDefinitionData(
                key: $pageComponent->value,
                type: RenderableTypeEnum::Page,
                livewire: $pageComponent->value,
            ));
        }

        return $this;
    }

    private function registerWidgetRenderables(): self
    {
        $registry = resolve(RenderableRegistry::class);

        foreach (WidgetComponentEnum::cases() as $widgetComponent) {
            $registry->register(new RenderableDefinitionData(
                key: $widgetComponent->value,
                type: 'layout-widget',
                blade: $widgetComponent->value,
            ));
        }

        // The Article widget prints the article's own text, as Page content does on other pages.
        $this->callAfterResolving(
            PageTextWidgetRegistry::class,
            static fn (PageTextWidgetRegistry $widgets): PageTextWidgetRegistry => $widgets->register(WidgetComponentEnum::Article->value),
        );

        $this->callAfterResolving(WidgetPickerCopyRegistry::class, static function (WidgetPickerCopyRegistry $registry): void {
            foreach (WidgetComponentEnum::cases() as $widgetComponent) {
                $registry->registerDrawn($widgetComponent->value, ...$widgetComponent === WidgetComponentEnum::Article ? [] : [WidgetGeneralFieldEnum::Words]);
                $registry->registerLines($widgetComponent->value, static fn (string $field): mixed => trans('capell-blog::widget_picker.' . Str::snake($widgetComponent->name) . '.' . $field), $widgetComponent->icon(), null, $widgetComponent === WidgetComponentEnum::Article ? 'page' : 'automatic');
            }

            // Both are drawn by the list of newest pages, whose words speak of pages.
            foreach (['latest-articles', 'popular-articles'] as $key) {
                $registry->registerLines($key, static fn (string $field): mixed => trans('capell-blog::widget_picker.' . Str::snake(Str::studly($key)) . '.' . $field), 'heroicon-o-newspaper', null, 'automatic');
            }
        });

        return $this;
    }

    private function registerAboutCommand(): self
    {
        if ($this->app->runningInConsole() && (class_exists(AboutCommand::class) && class_exists(InstalledVersions::class))) {
            AboutCommand::add('Capell', [
                self::$name => fn () => InstalledVersions::getPrettyVersion('capell-app/blog'),
            ]);
        }

        return $this;
    }

    private function registerRelationships(): self
    {
        Site::resolveRelationUsing(
            'tags',
            fn (Site $model): HasMany => $model->hasMany(Tag::class, 'site_id'),
        );

        Site::resolveRelationUsing(
            'articles',
            fn (Site $model): HasMany => $model->hasMany(Article::class, 'site_id'),
        );

        if (class_exists(Section::class)) {
            Tag::resolveRelationUsing(
                'sections',
                fn (Tag $model): MorphToMany => $model->morphedByMany(Section::class, 'taggable', 'taggables'),
            );
        }

        return $this;
    }

    private function registerPublicUrlContributors(): self
    {
        $publicUrlContributorContract = self::PUBLIC_URL_CONTRIBUTOR;

        if (interface_exists($publicUrlContributorContract)) {
            $this->app->singleton(BlogPublicUrlContributor::class);
            $this->app->tag([BlogPublicUrlContributor::class], $publicUrlContributorContract::TAG);
        }

        return $this;
    }

    private function registerFrontendRuntimeManifestContributors(): self
    {
        if (interface_exists(FrontendRuntimeManifestContributor::class)) {
            $this->app->tag([BlogFrontendRuntimeManifestContributor::class], FrontendRuntimeManifestContributor::TAG);
        }

        return $this;
    }

    private function registerFrontendRenderPreparation(): self
    {
        Event::listen(FrontendRenderPreparing::class, static function (FrontendRenderPreparing $event): void {
            $site = $event->renderContext->site;
            $language = $event->renderContext->language;

            if (! $site instanceof Site || ! $language instanceof Language) {
                return;
            }

            PrepareBlogFooterRenderDataAction::run($event->context, $site, $language);
        });

        return $this;
    }

    private function registerEditorialCalendarContributors(): self
    {
        BlogPublishingStudioBridge::registerEditorialCalendar($this->app);

        return $this;
    }

    private function registerTranslationEvents(): self
    {
        Event::listen('eloquent.saved: ' . Translation::class, ArticleTranslationSavedListener::class);
        Event::listen(PageUrlsRewritten::class, MoveArticlesWithBlogPage::class);

        return $this;
    }

    /**
     * Pages show the author's name and bio, so a change to either clears the
     * stored pages that recorded that author. This runs wherever the author is
     * edited, not only when a public page boots.
     */
    private function registerAuthorCacheInvalidation(): self
    {
        if (! CapellCore::isPackageAvailable('capell-app/html-cache') || ! $this->app->bound(HtmlCacheWatchedModels::class)) {
            return $this;
        }

        $userClass = (new Article)->getUserClass();

        if ($userClass !== '' && is_subclass_of($userClass, Model::class)) {
            try {
                $this->app->make(HtmlCacheWatchedModels::class)->watch($userClass, ['name', 'bio']);
            } catch (InvalidArgumentException) {
                // An app that registers its user model with Capell already has its changes clear the pages.
            }
        }

        return $this;
    }

    private function registerCacheInvalidationDependencies(): self
    {
        $registry = $this->app->make(CacheDependencyRegistry::class);
        $registry->declare(Article::class, [
            'page-tags-*',
            'site-*-blog-page',
            'site-*-archive-page',
            'site-*-tag-page',
            'site-tags-*',
        ]);

        $registry->declare(Tag::class, [
            'page-tags-*',
            'site-*-tag-page',
            'site-tags-*',
        ]);

        return $this;
    }

    private function registerTagCacheEvents(): self
    {
        Tag::created(function (Tag $tag): void {
            ClearBlogTagCacheAction::run($tag);
        });
        Tag::updating(function (Tag $tag): void {
            ClearBlogTagCacheAction::run($tag);
        });
        // A merge records the merged tags' addresses on the kept tag, then moves their articles onto it.
        Tag::updated(function (Tag $tag): void {
            if ($tag->wasChanged('merged_slug_aliases')) {
                ClearMergedTagCacheAction::run($tag);
            }
        });
        Tag::deleting(function (Tag $tag): void {
            ClearBlogTagCacheAction::run($tag);
        });

        return $this;
    }

    private function registerArticleMediaCacheEvents(): self
    {
        Event::listen(MediaHasBeenAddedEvent::class, function (MediaHasBeenAddedEvent $event): void {
            $model = $event->media->model;

            if (! $model instanceof Article) {
                return;
            }

            ClearBlogContentCacheAction::run($model);
        });

        return $this;
    }

    private function registerTypes(): self
    {
        $this->surface()->pageType(
            new PageTypeData(
                name: 'article',
                model: Article::class,
                label: fn (): string => __('capell-blog::generic.article'),
            ),
        );

        return $this;
    }

    private function registerScheduledArticlePublication(): self
    {
        $this->app->make(ScheduledPublicationRegistry::class)->register(Article::class);
        if ($this->app->runningInConsole()) {
            $sweep = new ScheduledArticlePublicationSweep;
            Event::listen(CommandStarting::class, $sweep->starting(...));
            Event::listen(CommandFinished::class, $sweep->finished(...));
        }

        return $this;
    }

    private function registerPublishingStudio(): self
    {
        BlogPublishingStudioBridge::registerWorkspaceModel();

        return $this;
    }
}
