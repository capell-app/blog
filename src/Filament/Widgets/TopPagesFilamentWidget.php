<?php

declare(strict_types=1);

namespace Capell\Blog\Filament\Widgets;

use Capell\Admin\Contracts\CapellFilamentWidgetContract;
use Capell\Admin\Filament\Concerns\GatedByRoleAndSettings;
use Capell\Admin\Filament\Concerns\HasDashboardDateRange;
use Capell\Blog\Bridges\Insights\BlogInsightsBridge;
use Capell\Blog\Data\Dashboard\TopPageData;
use Capell\Blog\Data\Dashboard\TopPagesData;
use Filament\Widgets\Widget;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Override;

final class TopPagesFilamentWidget extends Widget implements CapellFilamentWidgetContract
{
    use GatedByRoleAndSettings;
    use HasDashboardDateRange;

    protected static string $settingsKey = 'top_pages';

    /** @var list<string> */
    protected static array $rolesConfigKeys = ['administrator', 'super_admin'];

    protected string $view = 'capell-blog::filament.widgets.top-pages';

    /** @var int|string|array<string, int|null> */
    protected int|string|array $columnSpan = ['md' => 1];

    /**
     * @return array<string, mixed>
     */
    #[Override]
    protected function getViewData(): array
    {
        return ['data' => $this->getData()];
    }

    private function getData(): TopPagesData
    {
        [$rangeStart, $rangeEnd] = $this->getDashboardDateRange();
        $rows = BlogInsightsBridge::topPages($rangeStart, $rangeEnd);

        if (! $rows instanceof Collection) {
            return new TopPagesData(
                pages: TopPageData::collect([], Collection::class),
            );
        }

        $pages = $rows->map(fn (Model $row): TopPageData => new TopPageData(
            path: (string) $row->path,
            views: (int) $row->views,
        ));

        return new TopPagesData(
            pages: TopPageData::collect($pages, Collection::class),
        );
    }
}
