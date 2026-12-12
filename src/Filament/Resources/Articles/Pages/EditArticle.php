<?php

declare(strict_types=1);

namespace Capell\Blog\Filament\Resources\Articles\Pages;

use Capell\Admin\Filament\Actions\Page\ReplicatePageAction;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Blog\Filament\Actions\DuplicateArticleHeaderAction;
use Capell\Blog\Filament\Resources\Articles\ArticleResource;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Illuminate\Database\Eloquent\Model;
use Override;

class EditArticle extends EditPage
{
    use InteractsWithRecord;

    #[Override]
    public static function getResource(): string
    {
        return ArticleResource::class;
    }

    #[Override]
    public static function authorizeResourceAccess(): void
    {
        abort_unless(ArticleResource::canAccess(), 403);
    }

    #[Override]
    public static function canAccess(array $parameters = []): bool
    {
        $record = $parameters['record'] ?? null;

        if ($record instanceof Model) {
            return ArticleResource::canEdit($record);
        }

        return ArticleResource::canAccess();
    }

    /**
     * Core's Replicate action is typed for pages and cannot copy an article; Duplicate as new draft replaces it.
     *
     * @return array<Action|ActionGroup>
     */
    #[Override]
    protected function getHeaderActions(): array
    {
        return [
            ...array_values(array_filter(
                parent::getHeaderActions(),
                static fn (Action|ActionGroup $action): bool => ! $action instanceof ReplicatePageAction,
            )),
            DuplicateArticleHeaderAction::make(),
        ];
    }

    #[Override]
    protected function authorizeAccess(): void
    {
        abort_unless(ArticleResource::canEdit($this->getRecord()), 403);
    }
}
