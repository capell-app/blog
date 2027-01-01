<?php

declare(strict_types=1);

use Capell\Blog\Models\Article;
use Capell\Blog\Support\Creator\BlogCreator;
use Capell\Core\Enums\MediaCollectionEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Frontend\Facades\Frontend;
use Capell\Tags\Enums\TagTypeEnum;
use Capell\Tags\Models\Tag;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\TestingFrontend;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Support\Collection;

use function Pest\Laravel\get;

use Sinnbeck\DomAssertions\Asserts\AssertElement;
use Sinnbeck\DomAssertions\Asserts\BaseAssert;

uses(TestingFrontend::class);

test('article page with layout', function (): void {
    $translationLanguage = Language::factory()->create(['code' => 'fr', 'locale' => 'fr']);
    $site = Site::factory()->language($translationLanguage)->withTranslations()->create();
    $language = blogTestLanguage($site->language);
    $user = User::factory()->create();
    $blogCreator = resolve(BlogCreator::class);
    $blogCreator->createTagPage($site);

    $tags = Tag::factory()
        ->count(3)
        ->translate($language)
        ->type(TagTypeEnum::Page)
        ->sequence(fn (Sequence $sequence): array => [
            'name' => ['en' => 'Article tag ' . $sequence->index, $language->code => 'Article tag ' . $language->code . ' ' . $sequence->index],
            'slug' => ['en' => 'article-tag-' . $sequence->index, $language->code => 'article-tag-' . $language->code . '-' . $sequence->index],
        ])
        ->create();
    foreach ($tags as $tag) {
        expect($tag->getTranslation('name', $language->code))->not->toBe($tag->getTranslation('name', 'en'))
            ->and($tag->getTranslation('slug', $language->code))->not->toBe($tag->getTranslation('slug', 'en'));
    }

    $articles = Article::factory()
        ->site($site)
        ->state(['created_by' => $user->id])
        ->withTranslations()
        ->forEachSequence(
            ['name' => 'Article navigation item 1', 'visible_from' => now()->subDays(5)],
            ['name' => 'Article navigation item 2', 'visible_from' => now()->subDays(3)],
            ['name' => 'Article navigation item 3', 'visible_from' => now()->subDays(1)],
        )
        ->create();
    /** @var Article $article */
    $article = $articles->get(1);
    $article->tags()->attach($tags);
    $article
        ->addMedia(__DIR__ . '/../../Fixtures/test-image.jpg')
        ->preservingOriginal()
        ->toMediaCollection(MediaCollectionEnum::Image->value);
    $articleTags = $article->tags()->ordered()->get();
    $articlePageUrl = blogTestPageUrl($article->pageUrl);
    $articleTranslation = blogTestTranslation($article->translation);
    $articleTitle = (string) $articleTranslation->title;
    $visibleFrom = $article->visible_from;
    $previousArticle = blogTestArticle($articles->get(0));
    $nextArticle = blogTestArticle($articles->get(2));

    throw_unless($visibleFrom instanceof CarbonInterface, RuntimeException::class, 'Expected article visible date.');

    get($articlePageUrl->full_url)
        ->assertOk()
        ->assertDontSee('frontend-authoring', false)
        ->assertDontSee('data-editable', false)
        ->assertDontSee('signed-editor', false)
        ->assertDontSee('/admin', false)
        ->assertDontSee('filament', false)
        ->assertElementExists(
            'title',
            fn (AssertElement $elm): BaseAssert => $elm->containsText($articleTitle . ' | ' . $site->title),
        )
        ->assertElementExists(
            'h1',
            fn (AssertElement $elm): BaseAssert => $elm->containsText($articleTitle),
        )
        ->assertElementExists(
            'time.published-date',
            fn (AssertElement $elm): BaseAssert => $elm->has('datetime', $visibleFrom->toW3cString()),
        )
        ->assertElementExists(
            '.capell-page-article .breadcrumbs',
            fn (AssertElement $elm): BaseAssert => $elm
                ->containsText(__('capell-blog::generic.blog'))
                ->containsText($articleTitle),
        )
        ->assertElementExists(
            fn (AssertElement $body): BaseAssert => $body->contains('nav.breadcrumbs', count: 1),
        )
        ->assertElementExists(
            '.capell-page-article figure img',
            fn (AssertElement $elm): BaseAssert => $elm
                ->has('alt', $articleTitle),
        )
        ->assertElementExists(
            '.capell-blog-article-content',
            fn (AssertElement $elm): BaseAssert => $elm->doesntContain('img'),
        )
        ->assertElementExists(
            '.article-meta',
            function (AssertElement $elm) use ($articleTags, $language): BaseAssert {
                $assertion = $elm->find(
                    '.article-tags',
                    fn (AssertElement $tags): BaseAssert => $tags->contains('.tag-item', count: 3),
                );

                foreach ($articleTags as $tag) {
                    $assertion->containsText((string) $tag->translate('name', $language->code));
                }

                return $assertion;
            },
        )
        ->assertElementExists(
            '.article-meta .page-author',
            fn (AssertElement $elm): BaseAssert => $elm->containsText($user->name),
        )
        ->assertElementExists(
            '.neighbor-links',
            fn (AssertElement $elm): BaseAssert => $elm
                ->containsText(__('capell-blog::generic.previous_article'))
                ->containsText(__('capell-blog::generic.next_article'))
                ->containsText((string) blogTestTranslation($previousArticle->translation)->title)
                ->containsText((string) blogTestTranslation($nextArticle->translation)->title),
        )
        ->assertElementExists(
            '.layout-container.blog-latest-articles .widget-pages',
            fn (AssertElement $elm): BaseAssert => $elm->contains('.latest-articles-page-item', count: 2),
        )
        ->assertElementExists(fn (AssertElement $body): BaseAssert => $body->doesntContain('.capell-neighbor-links-mobile'));
});

test('article neighbor navigation skips adjacent articles without urls', function (): void {
    $site = Site::factory()->withTranslations()->create();
    $user = User::factory()->create();
    $blogCreator = resolve(BlogCreator::class);
    $blogCreator->createTagPage($site);

    $articles = Article::factory()
        ->site($site)
        ->state(['created_by' => $user->id])
        ->withTranslations()
        ->forEachSequence(
            ['name' => 'Eager article item 1', 'visible_from' => now()->subDays(5)],
            ['name' => 'Eager article item 2', 'visible_from' => now()->subDays(3)],
            ['name' => 'Eager article item 3', 'visible_from' => now()->subDays(1)],
        )
        ->create();

    $previousArticle = blogTestArticle($articles->get(0));
    $currentArticle = blogTestArticle($articles->get(1));
    $nextArticle = blogTestArticle($articles->get(2));
    $previousArticle->pageUrls()->delete();

    get(blogTestPageUrl($currentArticle->pageUrl)->full_url)
        ->assertOk()
        ->assertDontSeeText((string) blogTestTranslation($previousArticle->translation)->title)
        ->assertSeeText((string) blogTestTranslation($nextArticle->translation)->title);
});

test('article page renders without lazy-loading public blade relations', function (): void {
    $site = Site::factory()->withTranslations()->create();
    $user = User::factory()->create();

    resolve(BlogCreator::class)->createTagPage($site);

    $article = Article::factory()
        ->site($site)
        ->state(['created_by' => $user->id])
        ->withTranslations()
        ->create(['visible_from' => now()->subDay()]);
    $articleUrl = blogTestPageUrl($article->pageUrl)->full_url;
    $articleTitle = (string) blogTestTranslation($article->translation)->title;

    // Laravel only reports a lazy load on a model that was read together with others.
    Article::factory()
        ->count(3)
        ->site($site)
        ->state(['created_by' => $user->id])
        ->withTranslations()
        ->create(['visible_from' => now()->subDays(2)]);

    $previous = EloquentModel::preventsLazyLoading();
    EloquentModel::preventLazyLoading();

    try {
        get($articleUrl)
            ->assertOk()
            ->assertSeeText($articleTitle);
    } finally {
        EloquentModel::preventLazyLoading($previous);
    }
});

test('related article cache keeps current-page and tag-set listings isolated', function (): void {
    $site = Site::factory()->withTranslations()->create();
    $language = blogTestLanguage($site->language);
    $user = User::factory()->create();
    $blogCreator = resolve(BlogCreator::class);
    $blogCreator->createTagPage($site);

    $articleType = $blogCreator->createArticlePageType();
    $articleLayout = $blogCreator->createArticleLayout();
    $firstTag = Tag::factory()->translate($language)->type(TagTypeEnum::Page)->site($site)->create();
    $secondTag = Tag::factory()->translate($language)->type(TagTypeEnum::Page)->site($site)->create();

    $firstCurrent = Article::factory()
        ->site($site)
        ->layout($articleLayout)
        ->type($articleType)
        ->state(['created_by' => $user->id])
        ->withTranslations($language, ['title' => 'First current article'])
        ->create(['name' => 'First current article', 'visible_from' => now()->subDays(4)]);
    $firstRelated = Article::factory()
        ->site($site)
        ->layout($articleLayout)
        ->type($articleType)
        ->state(['created_by' => $user->id])
        ->withTranslations($language, ['title' => 'First related article'])
        ->create(['name' => 'First related article', 'visible_from' => now()->subDays(3)]);
    $secondCurrent = Article::factory()
        ->site($site)
        ->layout($articleLayout)
        ->type($articleType)
        ->state(['created_by' => $user->id])
        ->withTranslations($language, ['title' => 'Second current article'])
        ->create(['name' => 'Second current article', 'visible_from' => now()->subDays(2)]);
    $secondRelated = Article::factory()
        ->site($site)
        ->layout($articleLayout)
        ->type($articleType)
        ->state(['created_by' => $user->id])
        ->withTranslations($language, ['title' => 'Second related article'])
        ->create(['name' => 'Second related article', 'visible_from' => now()->subDay()]);

    $firstCurrent->tags()->attach($firstTag);
    $firstRelated->tags()->attach($firstTag);
    $secondCurrent->tags()->attach($secondTag);
    $secondRelated->tags()->attach($secondTag);

    /** @return array<int, int> */
    $relatedIdsFor = function (Article $article): array {
        get(blogTestPageUrl($article->pageUrl)->full_url)->assertOk();

        $relatedArticles = Frontend::getFrontendData('blog.related_articles');

        expect($relatedArticles)->toBeInstanceOf(Collection::class);

        /** @var Collection<int, Article> $relatedArticles */
        return $relatedArticles->pluck('id')->all();
    };

    $firstRelatedIds = $relatedIdsFor($firstCurrent);
    $secondRelatedIds = $relatedIdsFor($secondCurrent);
    $firstCacheHitIds = $relatedIdsFor($firstCurrent);

    expect($firstRelatedIds)
        ->toContain($firstRelated->id)
        ->not->toContain($firstCurrent->id)->not->toContain($secondRelated->id)
        ->and($secondRelatedIds)
        ->toContain($secondRelated->id)
        ->not->toContain($secondCurrent->id)->not->toContain($firstRelated->id)
        ->and($firstCacheHitIds)
        ->toBe($firstRelatedIds)
        ->not->toContain($firstCurrent->id);
});

test('article byline shows the chosen author rather than the record creator', function (): void {
    $site = Site::factory()->withTranslations()->create();
    $creator = User::factory()->create(['name' => 'Creator Person']);
    $author = User::factory()->create(['name' => 'Chosen Writer']);

    resolve(BlogCreator::class)->createTagPage($site);

    $article = Article::factory()
        ->site($site)
        ->state(['created_by' => $creator->id])
        ->withTranslations()
        ->create(['visible_from' => now()->subDay()]);
    $article->forceFill(['author_id' => $author->id])->saveQuietly();

    $response = get(blogTestPageUrl($article->refresh()->pageUrl)->full_url);

    $response->assertOk()
        ->assertElementExists(
            '.article-meta .page-author',
            fn (AssertElement $elm): BaseAssert => $elm->containsText('Chosen Writer'),
        );
    $response->assertDontSeeText('Creator Person');
});

test('an article prints a typed summary above its text, and never the text itself', function (?string $summary): void {
    $site = Site::factory()->withTranslations()->create();
    resolve(BlogCreator::class)->createTagPage($site);
    $article = Article::factory()
        ->site($site)
        ->withTranslations($site->languages, [
            'title' => 'Pruning roses',
            'content' => '<p>Cut above an outward bud.</p>',
            'meta' => $summary === null ? [] : ['summary' => $summary],
        ])
        ->create(['visible_from' => now()->subDay()]);

    get(blogTestPageUrl($article->pageUrl)->full_url)
        ->assertOk()
        ->assertElementExists(
            '.capell-blog-article-content',
            fn (AssertElement $elm): BaseAssert => $elm->containsText('Cut above an outward bud.'),
        )
        ->assertElementExists(
            '.capell-page-article header',
            fn (AssertElement $elm): BaseAssert => $elm
                ->containsText($summary ?? 'Pruning roses')
                ->doesntContainText('Cut above an outward bud.'),
        );
})->with([
    'without a summary' => [null],
    'with a summary' => ['When and how to prune.'],
]);
