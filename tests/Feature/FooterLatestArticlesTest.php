<?php

declare(strict_types=1);

use Capell\Blog\View\Components\Footer\Pages;
use Capell\Core\Models\Page;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;

it('leaves the latest articles out of the footer until there is one', function (): void {
    $article = static function (?string $url): Page {
        $page = Mockery::mock(Page::class)->makePartial();
        $page->shouldReceive('getPublishDate')->andReturn(CarbonImmutable::parse('2026-12-20 09:00:00'));
        $page->shouldReceive('getTranslation')->with('label')->andReturn('Winter hours');
        $page->setRelation('pageUrl', $url === null ? null : (object) ['full_url' => $url]);
        $page->setRelation('image', null);

        return $page;
    };
    $draw = static function (array $articles): string {
        $block = new Pages(['headingClass' => '']);
        $block->pages = collect($articles);
        $view = $block->render();

        return $view instanceof View ? $view->render() : $view;
    };

    // Catches: "Recent Articles: Check back later..." for the visitors of a site without articles.
    expect($draw([]))->toBe('')
        ->and($draw([$article(null)]))->toBe('')
        ->and($draw([$article('https://example.test/winter-hours')]))->toContain('Recent Articles')->toContain('Winter hours');
});
