<?php

declare(strict_types=1);

namespace Capell\Blog\Filament\Resources\Articles\Widgets;

use Capell\Blog\Actions\BuildArticleSeoOverviewAction;
use Capell\Blog\Data\ArticleList\ArticleSeoOverviewData;
use Capell\Blog\Models\Article;
use Capell\Core\Support\Permissions\SiteAccess;
use Filament\Widgets\Widget;
use Override;

/**
 * Search-snippet health for articles, collapsed by default so it stays out of
 * the way of day-to-day writing.
 */
final class ArticleSeoOverviewWidget extends Widget
{
    public ?string $resource = null;

    protected static bool $isLazy = true;

    protected string $view = 'capell-blog::filament.resources.articles.seo-overview';

    /** @var int|string|array<string, int|null> */
    protected int|string|array $columnSpan = 1;

    public function overview(): ArticleSeoOverviewData
    {
        return BuildArticleSeoOverviewAction::run(SiteAccess::current()->query(Article::class));
    }

    /**
     * @return array<string, mixed>
     */
    #[Override]
    protected function getViewData(): array
    {
        return ['overview' => $this->overview()];
    }
}
