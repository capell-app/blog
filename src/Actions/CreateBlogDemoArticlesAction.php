<?php

declare(strict_types=1);

namespace Capell\Blog\Actions;

use Capell\Blog\Enums\BlogLayoutEnum;
use Capell\Blog\Enums\BlogPageTypeEnum;
use Capell\Blog\Models\Article;
use Capell\Blog\Support\Creator\ArticleCreator;
use Capell\Blog\Support\DemoArticles;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Tags\Enums\TagTypeEnum;
use Capell\Tags\Models\Tag;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;

/**
 * Gives a site the articles of the demo, once. An article is never written a second time, so what somebody changed in
 * it stays, and one they put in the bin does not come back.
 *
 * @method static int run(Site $site)
 */
final class CreateBlogDemoArticlesAction
{
    use AsFake;
    use AsObject;

    /** Stands in the admin data of the site, so that it holds whatever somebody does to the articles. */
    private const string MARK = 'blog_demo_articles';

    /** @return int How many articles were added. */
    public function handle(Site $site): int
    {
        $language = $this->language($site);

        if (! $language instanceof Language) {
            return 0;
        }

        EnsureArticlePublishingDefaultsAction::run();

        return DB::transaction(function () use ($site, $language): int {
            // Read again and held to the end: a second run waits here and finds the mark, and admin data that
            // somebody saved since the caller read the site is not written over.
            $held = Site::query()->whereKey($site->getKey())->lockForUpdate()->firstOrFail();
            $stored = $held->getAttribute('admin');
            $admin = is_array($stored) ? $stored : [];
            $isMarked = is_array($admin[self::MARK] ?? null);
            $made = array_filter($isMarked ? $admin[self::MARK] : [], is_string(...));
            $added = 0;

            // The mark can be lost: the site form in the admin saves the admin data it has boxes for. The articles
            // are written together, so where one of them is found without the mark, all of them were here before,
            // and one that somebody renamed or removed for good must not come back.
            if (! $isMarked && Article::query()->withoutGlobalScopes()->where('site_id', $site->getKey())->whereIn('name', array_column(DemoArticles::all(), 'title'))->exists()) {
                $made = array_keys(DemoArticles::all());
            }

            foreach (array_diff_key(DemoArticles::all(), array_flip($made)) as $key => $words) {
                $made[] = $key;

                // Somebody's own article with this title stays the only one, also from the bin.
                if (Article::query()->withoutGlobalScopes()->where('site_id', $site->getKey())->where('name', $words['title'])->exists()) {
                    continue;
                }

                $this->create($site, $language, $words);
                $added++;
            }

            $held->forceFill(['admin' => [...$admin, self::MARK => array_values(array_unique($made))]])->saveQuietly();
            // The caller's copy holds what is stored now, so that a later save of it does not take the mark away.
            $site->setAttribute('admin', $held->getAttribute('admin'));
            $site->syncOriginalAttribute('admin');

            return $added;
        });
    }

    /** @param  array{title: string, summary: string, tags: list<string>, days_ago: int, image: int, content: string}  $words */
    private function create(Site $site, Language $language, array $words): void
    {
        $article = resolve(ArticleCreator::class)->createPage([
            'name' => $words['title'],
            'layout_key' => BlogLayoutEnum::Article->value,
            'type_key' => BlogPageTypeEnum::Article->value,
            'visible_from' => now()->subDays($words['days_ago']),
            'translations' => [
                $language->code => [
                    'title' => $words['title'],
                    'content' => $words['content'],
                    'summary' => $words['summary'],
                    'meta' => ['description' => $words['summary']],
                ],
            ],
        ], $site, new Collection([$language]));

        throw_unless($article instanceof Article, RuntimeException::class, 'The article creator must return an article.');

        $article->update(['meta' => [
            ...($article->meta ?? []),
            'image_source' => ['type' => 'url', 'url' => AssignExampleArticleImageAction::exampleImageUrl($words['image'])],
        ]]);
        UpdateArticleTagsAction::run([$article], array_map(
            static fn (string $tag): int => Tag::findOrCreateFromStringForSite($tag, TagTypeEnum::Page->value, $language->code, $site->id)->id,
            $words['tags'],
        ), UpdateArticleTagsAction::ADD);
    }

    /** The words are English, so an English part of the site gets them. A site without one shows them in its own language. */
    private function language(Site $site): ?Language
    {
        $languages = $site->languages()->get();

        return $languages->firstWhere('code', 'en')
            ?? $languages->firstWhere('id', $site->language_id)
            ?? $languages->first();
    }
}
