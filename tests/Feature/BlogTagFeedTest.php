<?php

declare(strict_types=1);

use Capell\Blog\Actions\EnsureBlogPublishingSurfaceAction;
use Capell\Blog\Data\BlogPublishingSurfaceRequestData;
use Capell\Blog\Models\Article;
use Capell\Blog\Support\Creator\BlogCreator;
use Capell\Blog\Support\Loader\TagLoader;
use Capell\Core\Contracts\PublicRead\EvaluatesPublicPageReadCandidatesIndividually;
use Capell\Core\Contracts\PublicRead\PublicPageReadEligibility;
use Capell\Core\Contracts\PublicRead\SchedulesPublicReadTransitions;
use Capell\Core\Data\PublicRead\PublicPageReadCandidateData;
use Capell\Core\Models\Language;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\PublicRead\PublicPageReadEligibilityRegistry;
use Capell\Tags\Enums\TagTypeEnum;
use Capell\Tags\Models\Tag;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\Relation;

use function Pest\Laravel\get;

it('sends the old address of a renamed tag to the present one in one step', function (): void {
    $fixture = blogTagFeedScenario();
    // The address the site itself links the tag with.
    $old = (string) parse_url($fixture['tagPageUrl'], PHP_URL_PATH);
    $base = substr($old, 0, -strlen($fixture['slug']));

    // A visit first, so that what the cache holds has to make way.
    get('https://example.com' . $old)->assertOk();

    $tag = Tag::query()->sole();

    foreach (['second', 'third'] as $slug) {
        $tag->update(['slug' => array_map(static fn (): string => $slug, $tag->getTranslations('slug'))]);
    }

    foreach ([$old, $base . 'second'] as $address) {
        $response = get('https://example.com' . $address)->assertStatus(301)->assertRedirect('https://example.com' . $base . 'third');

        // Kept by no browser for good: an address changed back would otherwise go round in a circle.
        expect($response->headers->get('Cache-Control'))->toMatch('/no-cache|no-store/');
    }

    get('https://example.com' . $base . 'third')->assertOk();
});

it('renders an RSS feed limited to the requested tag', function (): void {
    $fixture = blogTagFeedScenario();

    $xml = get('https://example.com/blog/tag/' . $fixture['slug'] . '/feed.xml')
        ->assertOk()
        ->assertHeader('content-type', 'application/rss+xml; charset=UTF-8')
        ->content();

    expect($xml)
        ->toContain('<rss version="2.0">')
        ->toContain('href="https://example.com/blog/tag/' . $fixture['slug'] . '/feed.xml" rel="self"')
        ->toContain('Tagged &amp; Published')
        ->not->toContain('Untagged article')
        ->not->toContain('Future tagged article')
        ->and(substr_count($xml, '<item>'))->toBe(1);
});

it('includes the tag name in the feed title', function (): void {
    $fixture = blogTagFeedScenario();

    $xml = get('https://example.com/blog/tag/' . $fixture['slug'] . '/feed.xml')
        ->assertOk()
        ->content();

    expect($xml)->toContain('Blog: ' . $fixture['tagName'] . '</title>');
});

it('renders an Atom variant of the tag feed', function (): void {
    $fixture = blogTagFeedScenario();

    $xml = get('https://example.com/blog/tag/' . $fixture['slug'] . '/feed.atom')
        ->assertOk()
        ->assertHeader('content-type', 'application/atom+xml; charset=UTF-8')
        ->content();

    expect($xml)
        ->toContain('<feed xmlns="http://www.w3.org/2005/Atom">')
        ->toContain('<link href="https://example.com/blog/tag/' . $fixture['slug'] . '/feed.atom" rel="self" type="application/atom+xml" />')
        ->toContain('Tagged &amp; Published')
        ->not->toContain('Untagged article');
});

it('returns 404 for an unknown tag slug', function (): void {
    blogTagFeedScenario();

    get('https://example.com/blog/tag/does-not-exist/feed.xml')->assertNotFound();
});

it('links the channel at the tag html page, not at the feed', function (): void {
    $fixture = blogTagFeedScenario();

    $xml = get('https://example.com/blog/tag/' . $fixture['slug'] . '/feed.xml')
        ->assertOk()
        ->content();

    expect($fixture['tagPageUrl'])
        ->toStartWith('https://example.com/')
        ->toEndWith('/' . $fixture['slug'])
        ->and($xml)
        ->toContain('<link>' . $fixture['tagPageUrl'] . '</link>')
        ->not->toContain('<link>https://example.com/blog/tag/' . $fixture['slug'] . '/feed.xml</link>')
        ->and($xml)
        ->toContain('href="https://example.com/blog/tag/' . $fixture['slug'] . '/feed.xml" rel="self"');
});

it('falls back to the blog url when the tag results page url is unresolvable', function (): void {
    $fixture = blogTagFeedScenario(unpublishTagPage: true);

    $xml = get('https://example.com/blog/tag/' . $fixture['slug'] . '/feed.xml')
        ->assertOk()
        ->content();

    expect($xml)
        ->not->toContain($fixture['tagPageUrl'])
        ->and($xml)
        ->toContain('<link>https://example.com/blog</link>')
        ->not->toContain('<link>https://example.com/blog/tag/' . $fixture['slug'] . '/feed.xml</link>');
});

/**
 * @return array{slug: string, tagName: string, tagPageUrl: string}
 */
function blogTagFeedScenario(bool $unpublishTagPage = false): array
{
    $blogCreator = resolve(BlogCreator::class);

    $siteDomain = SiteDomain::factory()
        ->default()
        ->create([
            'domain' => 'example.com',
            'path' => null,
            'scheme' => 'https',
        ]);
    $site = $siteDomain->site;
    $language = $siteDomain->language;

    expect($language)->toBeInstanceOf(Language::class);

    EnsureBlogPublishingSurfaceAction::run(
        new BlogPublishingSurfaceRequestData(site: $site),
    );
    $articleType = $blogCreator->createArticlePageType();
    $articleLayout = $blogCreator->createArticleLayout();

    $tag = Tag::factory()
        ->translate($language)
        ->type(TagTypeEnum::Page)
        ->create();

    $slug = (string) ($tag->getTranslations('slug')[$language->code] ?? '');
    $tagName = (string) ($tag->getTranslations('name')[$language->code] ?? '');

    expect($slug)->not->toBe('')
        ->and($tagName)->not->toBe('');

    $tagPage = blogTestPage(TagLoader::getTagResultsPage($site, $language));

    $tagPage->load(['pageUrl' => static function (Relation $query) use ($site, $language): void {
        $query->where('language_id', $language->id)
            ->where('site_id', $site->id)
            ->where('status', true);
    }]);
    $tagPage->pageUrl?->setRelation('siteDomain', $siteDomain);
    $tagPageUrl = $tag->getUrl($tagPage, $language);

    if ($unpublishTagPage) {
        PageUrl::query()
            ->where('pageable_type', $tagPage->getMorphClass())
            ->where('pageable_id', $tagPage->getKey())
            ->update(['status' => false]);
    }

    $tagged = Article::factory()
        ->site($site)
        ->layout($articleLayout)
        ->type($articleType)
        ->withTranslations($site->languages)
        ->hasAttached($tag)
        ->create([
            'name' => 'Tagged Published',
            'visible_from' => CarbonImmutable::parse('2026-01-15 10:00:00'),
        ]);
    $tagged->translation()->update([
        'title' => 'Tagged & Published',
        'content' => 'Tagged article body copy.',
    ]);

    Article::factory()
        ->site($site)
        ->layout($articleLayout)
        ->type($articleType)
        ->withTranslations($site->languages)
        ->hasAttached($tag)
        ->create([
            'name' => 'Future tagged article',
            'visible_from' => now()->addDay(),
        ]);

    Article::factory()
        ->site($site)
        ->layout($articleLayout)
        ->type($articleType)
        ->withTranslations($site->languages)
        ->create([
            'name' => 'Untagged article',
            'visible_from' => CarbonImmutable::parse('2026-01-16 10:00:00'),
        ]);

    return ['slug' => $slug, 'tagName' => $tagName, 'tagPageUrl' => $tagPageUrl];
}

it('makes every cache revalidate the tag feed while public-read rules exist', function (): void {
    $fixture = blogTagFeedScenario();
    blogTagFeedScheduledRules(120);

    $response = get('https://example.com/blog/tag/' . $fixture['slug'] . '/feed.xml')->assertOk();
    $directives = blogTagFeedScheduledRulesDirectives($response->headers->get('Cache-Control'));

    // A page gated after publication must vanish from the next request, so no
    // cache may serve a copy it has not revalidated, whatever the schedule says.
    expect($directives['public'] ?? null)->toBeTrue()
        ->and($directives['no-cache'] ?? null)->toBeTrue()
        ->and($directives)->not->toHaveKeys(['max-age', 's-maxage', 'stale-while-revalidate', 'stale-if-error'])
        ->and($response->headers->get('ETag'))->not->toBeNull();
});

/** Rules whose next public-read transition is $seconds from now. */
function blogTagFeedScheduledRules(int $seconds): void
{
    resolve(PublicPageReadEligibilityRegistry::class)->register(new readonly class($seconds) implements PublicPageReadEligibility, SchedulesPublicReadTransitions
    {
        use EvaluatesPublicPageReadCandidatesIndividually;

        public function __construct(private int $seconds) {}

        public function key(): string
        {
            return 'scheduled-feed-test';
        }

        public function isPubliclyReadable(PublicPageReadCandidateData $candidate): bool
        {
            return true;
        }

        public function nextPublicReadTransitionAfter(CarbonImmutable $now, ?int $siteId = null): CarbonImmutable
        {
            return $now->addSeconds($this->seconds);
        }
    });
}

/** @return array<string, int|true> */
function blogTagFeedScheduledRulesDirectives(?string $header): array
{
    $directives = [];

    foreach (array_filter(array_map(trim(...), explode(',', (string) $header))) as $directive) {
        [$name, $value] = array_pad(explode('=', $directive, 2), 2, null);
        $directives[mb_strtolower((string) $name)] = $value === null ? true : (int) $value;
    }

    return $directives;
}
