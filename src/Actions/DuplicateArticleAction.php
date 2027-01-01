<?php

declare(strict_types=1);

namespace Capell\Blog\Actions;

use Capell\Blog\Models\Article;
use Capell\Core\Actions\IncrementNameAction;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\Core\Support\Slug\SlugGenerator;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;

/**
 * Copies an article as a new draft. The copy keeps the layout, tags-free body and settings, but never the publish
 * or end date (the model's clone-exempt attributes), and gets a name and a URL slug of its own so it cannot
 * collide with the original.
 *
 * @method static Article run(Article $article)
 */
final class DuplicateArticleAction
{
    use AsFake;
    use AsObject;

    private const string NUMBER = '/ \((\d+)\)$/';

    public function handle(Article $article): Article
    {
        return $article->getConnection()->transaction(function () use ($article): Article {
            // A record shown in the editor carries loaded counts (canonical_pages_count); they are not columns,
            // so the copy is made from a fresh record, as Core's page replicate does.
            $article = $article->fresh() ?? throw new RuntimeException('The article no longer exists.');
            $article->loadMissing('translations');

            $replica = $article->duplicate();
            throw_if($replica === null, RuntimeException::class, 'The article could not be duplicated.');

            $replica->name = $this->name($article);
            // A null publish date means "live now", so the copy is held back with the draft sentinel instead.
            $replica->visible_from = PublishSentinel::draftValue();
            $replica->visible_until = null;
            $replica->save();

            foreach ($article->translations as $translation) {
                $replica->translations()->create([
                    ...$translation->only($translation->getFillable()),
                    'meta' => array_replace($translation->meta ?? [], ['slug' => $this->slug($article, $replica, $translation)]),
                ]);
            }

            return $replica->refresh();
        });
    }

    private function increment(mixed $name): string
    {
        $name = is_string($name) ? $name : '';
        $next = IncrementNameAction::run($name);

        return is_string($next) ? $next : $name . ' (2)';
    }

    private function name(Article $article): string
    {
        $name = $this->increment($article->name);

        while (Article::query()->where('site_id', $article->site_id)->where('name', $name)->exists()) {
            $name = $this->increment($name);
        }

        return $name;
    }

    /** The original's address with the number of the copy's name, or the next one that is free. */
    private function slug(Article $article, Article $replica, Translation $translation): string
    {
        $base = SlugGenerator::slug(trim((string) ($translation->slug ?? $translation->title ?? $article->name), '/'));

        // A copy of a copy counts on, and does not collect numbers.
        if (preg_match(self::NUMBER, $article->name, $own) === 1) {
            $base = Str::chopEnd($base, '-' . $own[1]);
        }

        $number = preg_match(self::NUMBER, $replica->name, $next) === 1 ? (int) $next[1] : 2;

        while (Translation::query()
            ->where('translatable_type', $article->getMorphClass())
            ->where('language_id', $translation->language_id)
            ->where('meta->slug', $base . '-' . $number)
            ->exists()) {
            $number++;
        }

        return $base . '-' . $number;
    }
}
