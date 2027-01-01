<?php

declare(strict_types=1);

namespace Capell\Blog\Listeners;

use Capell\Blog\Actions\StoreArticleReadingTimeAction;
use Capell\Blog\Models\Article;
use Capell\Core\Actions\SetupPageUrlsAction;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Illuminate\Database\Eloquent\Relations\Relation;

final class ArticleTranslationSavedListener
{
    public function __invoke(Translation $translation): void
    {
        $articleMorphAlias = Relation::getMorphAlias(Article::class);

        if ($articleMorphAlias === Article::class || $translation->translatable_type !== $articleMorphAlias) {
            return;
        }

        /** @var Article|null $article */
        $article = $translation->translatable()->first();

        if (! $article instanceof Article) {
            return;
        }

        StoreArticleReadingTimeAction::run($article);

        $article->loadMissing('site');

        // Core's own way for pages: it writes the address in each language and keeps the old one forwarding.
        if ($article->site instanceof Site) {
            SetupPageUrlsAction::run($article);
        }
    }
}
