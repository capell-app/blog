<?php

declare(strict_types=1);

namespace Capell\Blog\Filament\Resources\Articles\Widgets;

use Capell\Blog\Actions\ApplyArticleNeedsAttentionScopeAction;
use Capell\Blog\Filament\Resources\Articles\ArticleResource;
use Capell\Blog\Filament\Resources\Articles\Tables\ArticlePagesTable;
use Capell\Blog\Models\Article;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Support\Permissions\SiteAccess;
use Carbon\CarbonImmutable;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Database\Eloquent\Builder;
use Override;

/**
 * Draft, scheduled, published and needs-attention counts above the Articles
 * list. Each tile opens the list filtered to the articles it counts.
 */
final class ArticleStatusTilesWidget extends StatsOverviewWidget
{
    /** The listing's resource, passed by ListPages::getWidgetData(). */
    public ?string $resource = null;

    protected ?string $pollingInterval = null;

    /** @var int|string|array<string, int|null> */
    protected int|string|array $columnSpan = 'full';

    /**
     * @return array{draft: int, scheduled: int, published: int, needs_attention: int, next_scheduled: CarbonImmutable|null}
     */
    public function counts(): array
    {
        $query = self::articles();
        $next = $query->clone()->scheduled()->min('visible_from');

        return [
            'draft' => $query->clone()->draft()->count(),
            'scheduled' => $query->clone()->scheduled()->count(),
            'published' => $query->clone()->published()->count(),
            'needs_attention' => ApplyArticleNeedsAttentionScopeAction::run($query->clone())->count(),
            'next_scheduled' => $next !== null ? CarbonImmutable::make($next) : null,
        ];
    }

    public function filterUrl(string $tile): string
    {
        $filters = $tile === 'needs_attention'
            ? [ArticlePagesTable::NEEDS_ATTENTION_FILTER => ['isActive' => true]]
            : [ArticlePagesTable::PUBLISH_STATUS_FILTER => ['value' => PublishVisibilityStateEnum::from($tile)->value]];

        return $this->listResource()::getUrl('index') . '?' . http_build_query(['tableFilters' => $filters]);
    }

    /** @return array<int, Stat> */
    #[Override]
    protected function getStats(): array
    {
        $counts = $this->counts();

        return [
            $this->stat('draft', __('capell-blog::list.tiles.drafts'), $counts['draft'], 'heroicon-o-pencil-square', 'warning')
                ->description(__('capell-blog::list.tiles.drafts_description')),
            $this->stat('scheduled', __('capell-blog::list.tiles.scheduled'), $counts['scheduled'], 'heroicon-o-calendar', 'info')
                ->description($counts['next_scheduled'] instanceof CarbonImmutable
                    ? __('capell-blog::list.tiles.next_scheduled', ['date' => $counts['next_scheduled']->translatedFormat('j M Y, H:i')])
                    : __('capell-blog::list.tiles.nothing_scheduled')),
            $this->stat('published', __('capell-blog::list.tiles.published'), $counts['published'], 'heroicon-o-globe-alt', 'success')
                ->description(__('capell-blog::list.tiles.published_description')),
            $this->stat('needs_attention', __('capell-blog::list.tiles.needs_attention'), $counts['needs_attention'], 'heroicon-o-exclamation-triangle', 'danger')
                ->description(__('capell-blog::list.tiles.needs_attention_description')),
        ];
    }

    /**
     * @return Builder<Article>
     */
    private static function articles(): Builder
    {
        return SiteAccess::current()->query(Article::class);
    }

    private function stat(string $tile, string $label, int $count, string $icon, string $color): Stat
    {
        return Stat::make($label, number_format($count))
            ->icon($icon)
            ->color($count > 0 ? $color : 'gray')
            ->url($this->filterUrl($tile));
    }

    /** @return class-string<ArticleResource> */
    private function listResource(): string
    {
        return is_string($this->resource) && is_a($this->resource, ArticleResource::class, true)
            ? $this->resource
            : ArticleResource::class;
    }
}
