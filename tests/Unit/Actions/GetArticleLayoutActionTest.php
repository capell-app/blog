<?php

declare(strict_types=1);

use Capell\Blog\Actions\GetArticleLayoutAction;
use Capell\Core\Models\Layout;
use Capell\Core\Support\Creator\LayoutCreator;

it('retrieves article layout by key', function (): void {
    resolve(LayoutCreator::class)->create('default');
    $article = resolve(LayoutCreator::class)->create('article');

    expect(capell_test_instance(GetArticleLayoutAction::run(), Layout::class)->getKey())
        ->toBe(capell_test_instance($article, Layout::class)->getKey());
});

it('returns null when article layout does not exist', function (): void {
    $layout = GetArticleLayoutAction::run();

    expect($layout)->toBeNull();
});
