<?php

declare(strict_types=1);

use Capell\Blog\Actions\ApplyArticleNeedsAttentionScopeAction;
use Capell\Blog\Actions\BuildArticleReadinessAction;
use Capell\Blog\Actions\BuildArticleSocialPreviewAction;
use Capell\Blog\Filament\Resources\Articles\Pages\EditArticle;
use Capell\Blog\Models\Article;
use Capell\Core\Contracts\Media\MediaContract;
use Capell\Core\Models\Translation;
use Capell\Tests\Support\Concerns\CreatesAdminUser;

use function Pest\Livewire\livewire;

uses(CreatesAdminUser::class)->group('page', 'article');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

/** @param array<string, string> $meta */
function articleWithMeta(array $meta): Article
{
    $article = Article::factory()->withTranslations()->create();
    $translation = $article->translation()->firstOrFail();
    $translation->meta = [...(is_array($translation->meta) ? $translation->meta : []), ...$meta];
    $translation->save();

    return $article->refresh();
}

test('the preview uses the SEO title and description', function (): void {
    $card = BuildArticleSocialPreviewAction::run(articleWithMeta(['title' => 'A short title', 'description' => 'What the article says.']));

    expect($card)->toMatchArray(['title' => 'A short title', 'description' => 'What the article says.', 'title_cut' => false, 'description_cut' => false]);
});

test('the preview falls back to the excerpt when there is no SEO description', function (): void {
    $card = BuildArticleSocialPreviewAction::run(articleWithMeta(['description' => '', 'summary' => 'The excerpt.']));

    expect($card['description'])->toBe('The excerpt.');
});

test('the preview cuts a long title and description where search results do', function (): void {
    $card = BuildArticleSocialPreviewAction::run(articleWithMeta([
        'title' => str_repeat('t', 80),
        'description' => str_repeat('d', 200),
    ]));

    expect(mb_strlen($card['title']))->toBe(BuildArticleSocialPreviewAction::TITLE_LIMIT + 1)
        ->and(mb_strlen($card['description']))->toBe(BuildArticleSocialPreviewAction::DESCRIPTION_LIMIT + 1)
        ->and($card['title_cut'])->toBeTrue()
        ->and($card['description_cut'])->toBeTrue();
});

test('the editor sidebar shows the card, escaped, with a note when a limit is passed', function (): void {
    $article = articleWithMeta(['title' => '<b>Bold</b> title', 'description' => str_repeat('d', 200)]);

    livewire(EditArticle::class, ['record' => $article->getRouteKey()])
        ->assertSee('Search and social preview')
        ->assertSeeHtml('data-article-social-preview')
        ->assertSee('<b>Bold</b> title')
        ->assertDontSeeHtml('<b>Bold</b> title')
        ->assertSee('The description is cut after 160 characters.');
});

test('the editor sidebar says so when the article has no description', function (): void {
    $article = articleWithMeta(['description' => '', 'summary' => '']);

    livewire(EditArticle::class, ['record' => $article->getRouteKey()])->assertSee('No SEO description yet.');
});

test('the card shows the featured image', function (): void {
    $article = articleWithMeta(['title' => 'With picture']);
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true);
    assert(is_string($png));
    $article->addMediaFromString($png)->usingFileName('cover.png')->toMediaCollection('image');

    $card = BuildArticleSocialPreviewAction::run($article->refresh());

    expect($card['image'])->toBeString()->toContain('cover');
    livewire(EditArticle::class, ['record' => $article->getRouteKey()])->assertSeeHtml('src="' . $card['image'] . '"');
});

test('a picture chosen from the library counts as the featured image', function (): void {
    $article = articleWithMeta(['title' => 'With picture', 'summary' => 'The excerpt.', 'description' => 'What the article says.']);
    $picture = Mockery::mock(MediaContract::class);
    $picture->shouldReceive('getUrl')->andReturn('https://example.test/lighthouse.jpg');
    $article->setRelation('image', $picture);

    expect(BuildArticleSocialPreviewAction::run($article)['image'])->toBe('https://example.test/lighthouse.jpg')
        ->and(BuildArticleReadinessAction::run($article)['featured_image'])->toBeTrue();
});

test('an article with a library picture is not listed as one that needs a picture', function (): void {
    $ready = ['summary' => 'The excerpt.', 'description' => 'What the article says.'];
    $chosen = articleWithMeta($ready);
    $chosen->update(['meta' => [...(array) $chosen->meta, 'image_id' => 7]]);

    $without = articleWithMeta($ready);

    // Any model that is not Core's own media stands for the library of a package.
    config()->set('capell.media.model', Translation::class);

    expect(ApplyArticleNeedsAttentionScopeAction::run(Article::query())->pluck('id')->all())
        ->toContain($without->id)
        ->not->toContain($chosen->id);
});
