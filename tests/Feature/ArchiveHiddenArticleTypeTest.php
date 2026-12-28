<?php

declare(strict_types=1);

use Capell\Blog\Enums\BlogTypeGroupEnum;
use Capell\Blog\Models\Article;
use Capell\Blog\Support\Creator\BlogCreator;
use Capell\Blog\Support\PageArchiveService;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\Publishing\PublishSentinel;

// Fails on MySQL alone when a missing setting is not asked about: it answers "unknown", SQLite and MariaDB do not.
test('archive service counts articles unless their page type is hidden', function (array $typeMeta, int $months): void {
    $blogCreator = resolve(BlogCreator::class);
    $siteDomain = SiteDomain::factory()->default()->create();
    $articleType = $blogCreator->createArticlePageType();
    $articleType->forceFill(['meta' => $typeMeta])->saveQuietly();

    Article::factory()
        ->site($siteDomain->site)
        ->layout($blogCreator->createArticleLayout())
        ->state(['blueprint_id' => $articleType->getKey()])
        ->withTranslations($siteDomain->site->languages)
        ->forEachSequence(
            ['name' => 'Published', 'visible_from' => '2023-01-01'],
            ['name' => 'Expired', 'visible_from' => '2023-02-01', 'visible_until' => '2023-02-02'],
            ['name' => 'Draft', 'visible_from' => PublishSentinel::draftValue()],
        )
        ->create();

    expect(resolve(PageArchiveService::class)->getArchivedCountsByMonth(
        site: $siteDomain->site,
        language: $siteDomain->language,
        group: BlogTypeGroupEnum::Article->value,
    ))->toHaveCount($months);
})->with([
    'the article type of a new blog' => [['with_next_prev' => true], 1],
    'a hidden article type' => [['with_next_prev' => true, 'hidden' => true], 0],
]);
