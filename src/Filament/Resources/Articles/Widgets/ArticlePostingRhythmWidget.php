<?php

declare(strict_types=1);

namespace Capell\Blog\Filament\Resources\Articles\Widgets;

use Capell\Admin\Filament\ListKit\ListKit;
use Capell\Blog\Actions\BuildArticlePostingRhythmAction;
use Capell\Blog\Data\ArticleList\PostingRhythmData;
use Capell\Blog\Models\Article;
use Capell\Core\Support\Permissions\SiteAccess;
use Filament\Widgets\Widget;
use Override;

/**
 * A small bar strip of articles published per month over the last year, with
 * how long it has been since the latest article went live.
 */
final class ArticlePostingRhythmWidget extends Widget
{
    public ?string $resource = null;

    protected string $view = 'capell-blog::filament.resources.articles.posting-rhythm';

    /** @var int|string|array<string, int|null> */
    protected int|string|array $columnSpan = 'full';

    /** Shown once somebody wants charts above lists. */
    #[Override]
    public static function canView(): bool
    {
        return ListKit::showsCharts();
    }

    public function rhythm(): PostingRhythmData
    {
        return BuildArticlePostingRhythmAction::run(SiteAccess::current()->query(Article::class));
    }

    /**
     * @return array<string, mixed>
     */
    #[Override]
    protected function getViewData(): array
    {
        return ['rhythm' => $this->rhythm()];
    }
}
