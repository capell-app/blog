<?php

declare(strict_types=1);

namespace Capell\Blog\Filament\Actions;

use Capell\Blog\Actions\DuplicateArticleAction;
use Capell\Blog\Filament\Resources\Articles\ArticleResource;
use Capell\Blog\Models\Article;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Override;

/** Copies an article as a new draft, on the article editor and on each row of the articles list. */
final class DuplicateArticleHeaderAction extends Action
{
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('capell-blog::article.duplicate.label'))
            ->icon('heroicon-o-square-2-stack')
            ->color('gray')
            ->requiresConfirmation()
            ->modalHeading(__('capell-blog::article.duplicate.heading'))
            ->modalDescription(__('capell-blog::article.duplicate.description'))
            ->modalSubmitActionLabel(__('capell-blog::article.duplicate.submit'))
            ->visible(fn (?Article $record): bool => $record instanceof Article && $this->allowed($record))
            ->action(function (Article $record, Action $action): void {
                abort_unless($this->allowed($record), 403);

                $replica = DuplicateArticleAction::run($record);

                Notification::make()->success()->title(__('capell-blog::article.duplicate.done', ['name' => $replica->name]))->send();

                $action->redirect(ArticleResource::getUrl('edit', ['record' => $replica]));
            });
    }

    #[Override]
    public static function getDefaultName(): string
    {
        return 'duplicateArticle';
    }

    /** Duplicating makes a new article, so it needs both the replicate and the create permission. */
    private function allowed(Article $record): bool
    {
        return ArticleResource::canReplicate($record) && ArticleResource::canCreate();
    }
}
