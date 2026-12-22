<?php

declare(strict_types=1);

use Capell\Blog\Models\Article;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Tags\Enums\TagTypeEnum;
use Capell\Tags\Models\Tag;

// Bug caught: the article form's tag field created a new tag with no site, so the site's own tag lists and
// suggestions never showed it, and a tag the site already had could be duplicated as a site-less one.

/** @return array{article: Article, site: Site, language: Language} */
function articleTagSiteSurface(): array
{
    $language = Language::factory()->create();
    $site = Site::factory()->recycle($language)->withTranslations()->create();
    $article = Article::factory()->site($site)->withTranslations()->create();

    return ['article' => $article->refresh(), 'site' => $site, 'language' => $language];
}

it('gives a tag created from the article form the article site', function (): void {
    ['article' => $article, 'site' => $site, 'language' => $language] = articleTagSiteSurface();

    // The article form's tag field saves through this call.
    $article->syncTagsWithType(['Brand new topic'], TagTypeEnum::Page->value);

    $created = Tag::query()->where('name->' . $language->code, 'Brand new topic')->get();

    expect($created)->toHaveCount(1)
        ->and($created->first()?->site_id)->toBe($site->getKey())
        ->and($article->tags()->pluck('tags.id')->all())->toBe([$created->first()?->getKey()]);
});

it('reuses a tag the article site already has instead of creating another', function (): void {
    ['article' => $article, 'site' => $site, 'language' => $language] = articleTagSiteSurface();
    $existing = Tag::factory()->translate($language)->type(TagTypeEnum::Page)->site($site)->create([
        'name' => [$language->code => 'Existing topic'],
        'slug' => [$language->code => 'existing-topic'],
    ]);
    $tagCount = Tag::query()->count();

    $article->syncTagsWithType(['Existing topic'], TagTypeEnum::Page->value);

    expect(Tag::query()->count())->toBe($tagCount)
        ->and($article->tags()->pluck('tags.id')->all())->toBe([$existing->getKey()]);
});

it('gives a tag created by an untyped tag sync the article site', function (): void {
    ['article' => $article, 'site' => $site] = articleTagSiteSurface();
    $tagCount = Tag::query()->count();

    $article->syncTags(['Untyped topic']);
    $created = $article->tags()->sole();

    expect(Tag::query()->count())->toBe($tagCount + 1)
        ->and($created)->toBeInstanceOf(Tag::class)
        ->and($created->getAttribute('site_id'))->toBe($site->getKey());
});
