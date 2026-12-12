<?php

declare(strict_types=1);

namespace Capell\Blog\Actions;

use Capell\Blog\Models\Article;
use Capell\Core\Models\Translation;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * The editor's "ready to publish" checklist. It mirrors the list's
 * needs-attention rule, so an article with every item ticked leaves that tile.
 */
final class BuildArticleReadinessAction
{
    use AsFake;
    use AsObject;

    /**
     * @return array{featured_image: bool, excerpt: bool, seo_description: bool}
     */
    public function handle(Article $article): array
    {
        $translations = $article->translations()->get(['id', 'meta']);

        return [
            'featured_image' => $article->image()->exists(),
            'excerpt' => $translations->contains(fn (Translation $translation): bool => self::hasMeta($translation, 'summary')),
            'seo_description' => $translations->contains(fn (Translation $translation): bool => self::hasMeta($translation, 'description')),
        ];
    }

    private static function hasMeta(Translation $translation, string $key): bool
    {
        $meta = $translation->meta;
        $value = is_array($meta) ? ($meta[$key] ?? null) : null;

        return is_scalar($value) && trim((string) $value) !== '';
    }
}
