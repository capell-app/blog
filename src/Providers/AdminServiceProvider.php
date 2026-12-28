<?php

declare(strict_types=1);

namespace Capell\Blog\Providers;

use Capell\Admin\Data\AdminSurfaceContributionData;
use Capell\Admin\Enums\ConfiguratorTypeEnum;
use Capell\Admin\Enums\ResourceEnum as AdminResourceEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Blog\Actions\EnsureBlogPublishingSurfaceAction;
use Capell\Blog\Bridges\Navigation\BlogNavigationBridge;
use Capell\Blog\Data\BlogPublishingSurfaceRequestData;
use Capell\Blog\Enums\ResourceEnum;
use Capell\Blog\Enums\WidgetComponentEnum;
use Capell\Blog\Enums\WidgetConfiguratorEnum;
use Capell\Blog\Filament\Configurators\Articles\ArticlePageConfigurator;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Core\Support\Packages\PackageSurfaceRegistrar;
use Capell\Core\Support\Packages\RegistersInstalledRuntime;
use Capell\LayoutBuilder\Enums\ComponentTypeEnum;
use Capell\LayoutBuilder\Support\Creator\KeptRecords;
use Filament\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\ServiceProvider;
use Override;

final class AdminServiceProvider extends ServiceProvider
{
    use RegistersInstalledRuntime;

    private const string LAYOUT_BUILDER_COMPONENT_TYPE_ENUM = ComponentTypeEnum::class;

    private const string LAYOUT_BUILDER_CONFIGURATOR_TYPE_ENUM = \Capell\LayoutBuilder\Enums\ConfiguratorTypeEnum::class;

    #[Override]
    public function register(): void
    {
        $this->registerInstalledRuntime(BlogServiceProvider::$packageName, 'admin');
    }

    protected function bootInstalledRuntime(): void
    {
        $this->registerResources();
        $this->registerWidgetComponents();
        $this->registerConfigurators();
        $this->registerDefaultPages();
        BlogNavigationBridge::registerListener();
    }

    /** @param  Collection<int, Language>|null  $languages */
    private static function makeDefaultPages(Site $site, ?Collection $languages): void
    {
        $lines = KeptRecords::during(static function () use ($site, $languages): void {
            EnsureBlogPublishingSurfaceAction::run(new BlogPublishingSurfaceRequestData(site: $site, languages: $languages));
        })->lines();

        if ($lines === []) {
            return;
        }

        // Both default pages come here; the second notification replaces the first.
        Notification::make('blog-setup-kept')
            ->info()
            ->title(__('capell-blog::messages.setup_kept_changes'))
            ->body(implode(' ', array_map(e(...), $lines)))
            ->persistent()
            ->send();
    }

    private function registerResources(): void
    {
        CapellAdmin::contributeToAdminSurface(AdminSurfaceContributionData::resource(
            class: ResourceEnum::Article->value,
            group: AdminResourceEnum::Page->name,
            name: strtolower(ResourceEnum::Article->name),
        ));

    }

    private function registerWidgetComponents(): void
    {
        if (! enum_exists(self::LAYOUT_BUILDER_COMPONENT_TYPE_ENUM)) {
            return;
        }

        $widgetComponents = [];

        foreach (WidgetComponentEnum::cases() as $widgetComponent) {
            $widgetComponents[$widgetComponent->name] = $widgetComponent->value;
        }

        resolve(PackageSurfaceRegistrar::class)->components(
            self::LAYOUT_BUILDER_COMPONENT_TYPE_ENUM::Widget->name,
            $widgetComponents,
        );
    }

    private function registerConfigurators(): void
    {
        CapellAdmin::contributeToAdminSurface(AdminSurfaceContributionData::configurator(
            class: ArticlePageConfigurator::class,
            group: ConfiguratorTypeEnum::Page->value,
            name: ArticlePageConfigurator::getKey(),
        ));

        if (! enum_exists(self::LAYOUT_BUILDER_CONFIGURATOR_TYPE_ENUM)) {
            return;
        }

        foreach (WidgetConfiguratorEnum::cases() as $configurator) {
            $configuratorClass = $configurator->value;

            if (! class_exists($configuratorClass)) {
                continue;
            }

            CapellAdmin::contributeToAdminSurface(AdminSurfaceContributionData::configurator(
                class: $configuratorClass,
                group: self::LAYOUT_BUILDER_CONFIGURATOR_TYPE_ENUM::Widget->value,
                name: $configuratorClass::getKey(),
            ));
        }
    }

    private function registerDefaultPages(): void
    {
        CapellAdmin::serving(function (): void {
            CapellCore::addDefaultPage('blog', 'Blog', self::makeDefaultPages(...));

            CapellCore::addDefaultPage('archives', 'Blog Archives', self::makeDefaultPages(...));
        });
    }
}
