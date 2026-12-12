<?php

declare(strict_types=1);

namespace Capell\Blog\Actions;

use Capell\Blog\Models\Article;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Keeps the article's word count and reading time in its meta, so the list and the editor read a stored value.
 * Saved quietly and only when a value changed: it runs on every translation save and must not loop or touch
 * the modified time of an unchanged article.
 */
final class StoreArticleReadingTimeAction
{
    use AsFake;
    use AsObject;

    public function handle(Article $article): void
    {
        $reading = CalculateArticleReadingTimeAction::run($article);
        $meta = is_array($article->meta) ? $article->meta : [];

        if (($meta['word_count'] ?? null) === $reading['words'] && ($meta['reading_minutes'] ?? null) === $reading['minutes']) {
            return;
        }

        $article->forceFill(['meta' => [...$meta, 'word_count' => $reading['words'], 'reading_minutes' => $reading['minutes']]])->saveQuietly();
    }
}
