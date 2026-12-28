<?php

declare(strict_types=1);

use Capell\Blog\Actions\BuildBlogFeedXmlAction;
use Capell\Blog\Actions\BuildBlogResultsViewDataAction;
use Capell\Blog\Data\ArticleNeighborLinkData;
use Capell\Blog\Models\Article;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Contracts\PublicRead\HidesPublicPageText;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\PublicRead\PublicPageTextRegistry;

/*
 * An article without an excerpt gets one from its text, so each place that prints
 * an excerpt must ask whether that text is hidden from visitors.
 */
it("makes no excerpt from an article's hidden text, and keeps one somebody typed", function (Closure $read): void {
    $domain = SiteDomain::factory()->default()->create(['domain' => 'example.com', 'path' => null, 'scheme' => 'https']);
    $article = Article::factory()->site($domain->site)->withTranslations($domain->site->languages, [
        'title' => 'Pruning roses', 'content' => '<p>Cut above an outward bud.</p>', 'meta' => [],
    ])->create(['visible_from' => now()->subDay()]);

    expect($read($article->fresh(), $domain))->toContain('Pruning roses')->toContain('Cut above');

    resolve(PublicPageTextRegistry::class)->register(new class implements HidesPublicPageText
    {
        public function key(): string
        {
            return 'test';
        }

        public function hidesPublicPageText(array $pages): array
        {
            return array_map(static fn (Pageable $page): bool => $page instanceof Article && $page->relationLoaded('layout'), $pages);
        }
    });
    expect($read($article->fresh(), $domain))->toContain('Pruning roses')->not->toContain('Cut above');

    $translation = $article->translations()->firstOrFail();
    $translation->update(['meta' => [...(array) $translation->meta, 'summary' => 'When and how to prune.']]);
    expect($read($article->fresh(), $domain))->toContain('When and how to prune.')->not->toContain('Cut above');
})->with([
    'RSS feed' => [static fn (Article $article, SiteDomain $domain): string => BuildBlogFeedXmlAction::run($domain)],
    'Atom feed' => [static fn (Article $article, SiteDomain $domain): string => BuildBlogFeedXmlAction::run($domain, format: 'atom')],
    'article list' => [static fn (Article $article): string => view('capell-blog::livewire.page.results-slot', [
        'results' => $results = collect([$article->load('translation', 'pageUrl')]),
        'noResultsText' => null,
        'resultItems' => BuildBlogResultsViewDataAction::run($results)->resultItems,
    ])->render()],
    'previous and next links' => [static fn (Article $article): string => (string) ArticleNeighborLinkData::fromPage($article->load('translation', 'pageUrl'))?->toJson()],
]);
