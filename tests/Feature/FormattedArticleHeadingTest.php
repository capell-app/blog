<?php

declare(strict_types=1);

use Capell\Blog\Actions\EnsureBlogPublishingSurfaceAction;
use Capell\Blog\Data\BlogPublishingSurfaceRequestData;
use Capell\Blog\Models\Article;
use Capell\Blog\Support\Creator\BlogCreator;
use Capell\Core\Models\SiteDomain;
use Capell\Tests\Support\RenderedHtml;
use Carbon\CarbonImmutable;

use function Pest\Laravel\get;
use function Pest\Laravel\travelTo;

it('shows the formatted title in the h1 of a blog page, and the plain title in lists', function (string $kind): void {
    travelTo(CarbonImmutable::parse('2026-06-10 09:00:00'));
    $creator = resolve(BlogCreator::class);
    $domain = SiteDomain::factory()->default()->create(['domain' => 'formatted-blog.example.test', 'path' => null, 'scheme' => 'https']);
    $surface = EnsureBlogPublishingSurfaceAction::run(new BlogPublishingSurfaceRequestData(site: $domain->site));
    $article = Article::factory()
        ->site($domain->site)
        ->layout($creator->createArticleLayout())
        ->type($creator->createArticlePageType())
        ->withTranslations($domain->site->languages, ['title' => 'Pruning old roses'])
        ->create(['visible_from' => CarbonImmutable::parse('2026-06-01 09:00:00')]);
    $words = $article->translations()->firstOrFail();
    $words->update(['meta' => [...(array) $words->meta, 'title_html' => 'Pruning <em>old</em> roses<script>alert(1)</script>']]);

    $html = (string) get('https://formatted-blog.example.test' . ($kind === 'article' ? $article->pageUrl()->value('url') : '/blog'))->assertOk()->getContent();
    $document = new RenderedHtml($html);

    expect($document->count('//h1/em[.="old"]'))->toBe($kind === 'article' ? 1 : 0)
        ->and(substr_count($html, '<em>old</em>'))->toBe($kind === 'article' ? 1 : 0)
        ->and($html)->toContain('Pruning old roses');
})->with(['article', 'list']);
