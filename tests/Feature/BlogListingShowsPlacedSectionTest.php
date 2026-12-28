<?php

declare(strict_types=1);

use Capell\Blog\Actions\EnsureBlogPublishingSurfaceAction;
use Capell\Blog\Data\BlogPublishingSurfaceRequestData;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\SiteDomain;
use Capell\Tests\Support\SectionInAssetsWidget;

use function Pest\Laravel\get;

it('shows a visitor the section an editor placed on the blog listing', function (): void {
    // Bug caught: the page answered 500, because nothing told the theme how to draw a section.
    $domain = SiteDomain::factory()->default()->create(['domain' => 'listing-section.example.test', 'path' => null, 'scheme' => 'https']);
    EnsureBlogPublishingSurfaceAction::run(new BlogPublishingSurfaceRequestData(site: $domain->site));
    $page = PageUrl::query()->where('url', '/blog')->firstOrFail()->pageable()->firstOrFail();
    throw_unless($page instanceof Page, RuntimeException::class, 'Expected the blog listing page.');
    SectionInAssetsWidget::place($page->layout()->firstOrFail(), $domain->site->language, 'Opening hours');

    get('https://listing-section.example.test/blog')->assertOk()->assertSeeText('Opening hours');
});
