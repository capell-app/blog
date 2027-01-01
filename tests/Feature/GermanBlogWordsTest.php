<?php

declare(strict_types=1);

use Capell\Blog\Actions\BuildBlogFeedXmlAction;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\SiteDomain;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Blade;

it('writes the heading and the dates of the latest articles in the language of the page', function (): void {
    // Catches: "Recent Articles" and "20 Dec 2026" on a German page, beside a list that says "20 Dez 2026".
    config()->set('capell-frontend.date_format', 'd M Y');
    app()->setLocale('de');
    $date = CarbonImmutable::parse('2026-12-20 09:00:00');
    $article = Mockery::mock(Page::class)->makePartial();
    $article->shouldReceive('getPublishDate')->andReturn($date);
    $article->shouldReceive('getTranslation')->with('label')->andReturn('Winterpause');
    $article->setRelation('pageUrl', (object) ['full_url' => 'https://example.test/winterpause']);
    $article->setRelation('image', null);

    $html = view('capell-blog::components.footer.pages', ['headingClass' => '', 'pages' => collect([$article])])->render();

    expect($html)->toContain('Neueste Artikel')
        ->toContain('20 Dez 2026')
        ->not->toContain('Recent Articles')
        ->not->toContain('20 Dec 2026');
});

it('writes the date above an article in the language of the page', function (): void {
    config()->set('capell-frontend.date_format', 'd M Y');
    app()->setLocale('de');

    $html = Blade::render('<x-capell-blog::page.published-date :date="$date" />', ['date' => CarbonImmutable::parse('2026-12-20 09:00:00')]);

    expect($html)->toContain('20 Dez 2026')->not->toContain('20 Dec 2026');
});

it('describes the feed in the language of its articles', function (): void {
    $german = Language::factory()->forCountry('German', 'de', 'de', 'de', 1, true)->create();
    $domain = SiteDomain::factory()->default()->language($german)->create();
    app()->setLocale('en');

    expect(BuildBlogFeedXmlAction::run($domain))->toContain('Neueste Artikel')->not->toContain('atest articles');
});
