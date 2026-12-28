<?php

declare(strict_types=1);

namespace Capell\Blog\Support\History;

use Capell\Blog\Actions\ClearArticleTagChangeCacheAction;
use Capell\Blog\Models\Article;
use Capell\Core\Actions\SetupPageUrlsAction;
use Capell\Core\EventSourcing\Concerns\SerializesTranslationsAndUrls;
use Capell\Core\EventSourcing\Contracts\EventSourcedStateSerializer;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\Tags\Models\Tag;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * What one version of an article holds: its own settings, its words in each language, its web addresses and
 * its tags. A restore writes them back with model events off, so it records one new version and no others.
 */
final class ArticleStateSerializer implements EventSourcedStateSerializer
{
    use SerializesTranslationsAndUrls;

    /** @return array<string, mixed> */
    public function capture(Model $model): array
    {
        $article = $this->asArticle($model);

        return [
            'attributes' => [
                'name' => $article->name,
                'blueprint_id' => $article->blueprint_id,
                'layout_id' => $article->layout_id,
                'site_id' => $article->site_id,
                'author_id' => $article->getAttribute('author_id'),
                'order' => $article->order,
                'meta' => $article->meta,
                'visible_from' => $article->visible_from?->toIso8601String(),
                'visible_until' => $article->visible_until?->toIso8601String(),
            ],
            ...$this->captureTranslationsAndUrls($article),
            'tags' => $article->tags()->allRelatedIds()->map(intval(...))->sort()->values()->all(),
        ];
    }

    /**
     * @param  array{attributes?: array<string, mixed>, translations?: list<array<string, mixed>>, pageUrls?: list<array<string, mixed>>, tags?: list<int>}  $state
     */
    public function restore(Model $model, array $state): void
    {
        $article = $this->asArticle($model);

        // Written with model events off, so the guards on those events never see it.
        PageReviewGuard::refuseUnreviewedRestore($article, $state);

        $tagsChanged = false;

        try {
            DB::transaction(function () use ($article, $state, &$tagsChanged): void {
                Model::withoutEvents(function () use ($article, $state, &$tagsChanged): void {
                    $attributes = $state['attributes'] ?? [];

                    $article->forceFill([
                        'name' => $attributes['name'] ?? $article->name,
                        'blueprint_id' => $attributes['blueprint_id'] ?? $article->blueprint_id,
                        'layout_id' => $attributes['layout_id'] ?? $article->layout_id,
                        'site_id' => $attributes['site_id'] ?? $article->site_id,
                        'author_id' => $attributes['author_id'] ?? $article->getAttribute('author_id'),
                        'order' => $attributes['order'] ?? null,
                        'meta' => $attributes['meta'] ?? null,
                        'visible_from' => $attributes['visible_from'] ?? null,
                        'visible_until' => $attributes['visible_until'] ?? null,
                    ])->saveQuietly();

                    $this->restoreTranslations($article, $state['translations'] ?? []);
                    $this->restorePageUrls($article, $state['pageUrls'] ?? []);

                    // Without a word about tags they stay. One deleted since is left out rather than brought back.
                    if (array_key_exists('tags', $state)) {
                        $changes = $article->tags()->sync(Tag::query()->whereKey($state['tags'])->pluck('id')->all());
                        $tagsChanged = $changes['attached'] !== [] || $changes['detached'] !== [];
                    }
                });

                // A version recorded before the article had an address gets the one its words give it.
                if (($state['pageUrls'] ?? []) === []) {
                    SetupPageUrlsAction::run($article, updateDescendants: false);
                }
            });
        } catch (Throwable $throwable) {
            // Nothing was saved, so the article held in memory must not say otherwise.
            $article->refresh();

            throw $throwable;
        }

        // The pages of the tags it left, and of those it joined, list different articles now.
        if ($tagsChanged) {
            ClearArticleTagChangeCacheAction::run([$article]);
        }
    }

    private function asArticle(Model $model): Article
    {
        throw_unless($model instanceof Article, InvalidArgumentException::class, sprintf('Expected an article, got %s.', $model::class));

        return $model;
    }
}
