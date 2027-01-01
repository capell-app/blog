<?php

declare(strict_types=1);

use Capell\Blog\Models\Article;

it('media attached to article stores correct model type', function (): void {
    $article = Article::factory()->create();

    $article->addMedia(__DIR__ . '/../Fixtures/test-image.jpg')
        ->preservingOriginal()
        ->toMediaCollection();

    $media = $article->getMedia()->first();

    expect($media->model_type)
        ->toBe('article')
        ->and($media->model_id)
        ->toBe($article->id);
});
