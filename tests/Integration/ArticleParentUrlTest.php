<?php

declare(strict_types=1);

use Capell\Blog\Models\Article;
use Capell\Blog\Support\Creator\BlogCreator;
use Capell\Core\Models\SiteDomain;

it('gives an article parent URL that starts with one slash', function (): void {
    $site = SiteDomain::factory()->default()->create()->site;
    resolve(BlogCreator::class)->createBlogPage($site);
    $article = Article::factory()->createOne(['site_id' => $site->getKey()]);

    expect($article->getParentUrl($site->language))->toBe('/blog');
});
