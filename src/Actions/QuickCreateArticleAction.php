<?php

declare(strict_types=1);

namespace Capell\Blog\Actions;

use Capell\Blog\Filament\Resources\Articles\ArticleResource;
use Capell\Blog\Models\Article;
use Capell\Core\Actions\IncrementNameAction;
use Capell\Core\Actions\PageSavedAction;
use Capell\Core\Models\Language;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\Core\Support\Slug\SlugGenerator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Creates a draft article from the short "New article" form. The title also becomes the
 * search title and the address, and the summary becomes the excerpt and the search
 * description, so a new article starts with its SEO filled in. Each can be changed in
 * the editor, which opens straight after.
 *
 * @method static Article run(string $title, ?string $summary, int $siteId, int $languageId, ?int $blueprintId = null)
 */
final class QuickCreateArticleAction
{
    use AsFake;
    use AsObject;

    /** Search engines show about this many characters of a description. */
    public const int DESCRIPTION_LENGTH = 160;

    public function handle(string $title, ?string $summary, int $siteId, int $languageId, ?int $blueprintId = null): Article
    {
        $title = Str::squish($title);
        $summary = filled($summary) ? Str::squish($summary) : null;

        $attributes = [
            'name' => $title,
            'site_id' => $siteId,
            'blueprint_id' => $blueprintId,
        ];

        // Fills the article layout, the eligible blueprint and the site the actor may use, as the full create form does.
        ArticleResource::mutateFormDataBeforeCreate($attributes);

        throw_if(
            blank($attributes['layout_id'] ?? null),
            ValidationException::withMessages(['layout_id' => __('capell-blog::generic.quick_create_article_no_layout')]),
        );

        // The site came back checked against the actor's access; the language must be one that site publishes in.
        $site = Site::query()->with('languages')->whereKey($attributes['site_id'])->firstOrFail();
        throw_unless(
            $site->language_id === $languageId || $site->languages->contains('id', $languageId),
            ValidationException::withMessages(['language_id' => __('capell-blog::generic.quick_create_article_language_unavailable')]),
        );

        $attributes['visible_from'] = PublishSentinel::draftValue();

        $meta = array_filter([
            'slug' => $this->uniqueSlug($title, $site, $languageId),
            'title' => $title,
            'summary' => $summary,
            'description' => $summary !== null ? Str::limit($summary, self::DESCRIPTION_LENGTH, '…', preserveWords: true) : null,
        ], static fn (?string $value): bool => $value !== null);

        return DB::transaction(function () use ($attributes, $languageId, $title, $meta): Article {
            $article = Article::query()->create($attributes);
            $article->translations()->create([
                'language_id' => $languageId,
                'title' => $title,
                'content' => [],
                'meta' => $meta,
            ]);

            PageSavedAction::run($article, [...$attributes, 'translations' => [['language_id' => $languageId, 'title' => $title, 'meta' => $meta]]]);

            return $article->refresh();
        });
    }

    /**
     * A title whose address is already taken on this site, by any page type, or that another
     * article on the site already uses in this language, gets a numbered address instead of
     * being refused. Other sites have their own addresses.
     */
    private function uniqueSlug(string $title, Site $site, int $languageId): string
    {
        $language = Language::query()->findOrFail($languageId);
        $parentUrl = rtrim((new Article)->setRelation('site', $site)->forceFill(['site_id' => $site->getKey()])->getParentUrl($language), '/');
        $name = $title;
        $slug = SlugGenerator::slug($name);

        while ($this->addressTaken($site, $languageId, $slug, $parentUrl . '/' . $slug)) {
            $next = IncrementNameAction::run($name);
            $name = is_string($next) ? $next : $name . ' (2)';
            $slug = SlugGenerator::slug($name);
        }

        return $slug;
    }

    private function addressTaken(Site $site, int $languageId, string $slug, string $url): bool
    {
        if (PageUrl::query()
            ->where('site_id', $site->getKey())
            ->where('language_id', $languageId)
            ->where('url', $url)
            ->exists()) {
            return true;
        }

        return Translation::query()
            ->where('translatable_type', (new Article)->getMorphClass())
            ->where('language_id', $languageId)
            ->where('meta->slug', $slug)
            ->whereIn('translatable_id', Article::query()->withoutGlobalScopes()->select('id')->where('site_id', $site->getKey()))
            ->exists();
    }
}
