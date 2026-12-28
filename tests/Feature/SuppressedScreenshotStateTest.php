<?php

declare(strict_types=1);

use Capell\Blog\Actions\SeedBlogScreenshotFixtureAction;
use Capell\Blog\Models\Article;
use Capell\Blog\Support\Creator\BlogCreator;
use Capell\Core\Models\SiteDomain;
use Capell\LayoutBuilder\Actions\InstallPackageAction;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\ScreenshotManifest;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    $this->actingAsAdmin();
    $captureEmail = getenv('CAPELL_SCREENSHOT_ADMIN_EMAIL');
    putenv('CAPELL_SCREENSHOT_ADMIN_EMAIL=' . $this->authenticatedUser()->email);
    $this->beforeApplicationDestroyed(static function () use ($captureEmail): void {
        putenv($captureEmail === false ? 'CAPELL_SCREENSHOT_ADMIN_EMAIL' : 'CAPELL_SCREENSHOT_ADMIN_EMAIL=' . $captureEmail);
    });
    putenv('CAPELL_SCREENSHOT_FIXTURE=record-state');
    putenv('CAPELL_SCREENSHOT_APP_PATH=' . base_path());
});

afterEach(function (): void {
    putenv('CAPELL_SCREENSHOT_FIXTURE');
    putenv('CAPELL_SCREENSHOT_APP_PATH');
});

it('opens the populated article index, actual article form and public blog', function (): void {
    InstallPackageAction::run();
    $domain = SiteDomain::factory()->default()->create();
    resolve(BlogCreator::class)->setup($domain->site);
    SeedBlogScreenshotFixtureAction::run();
    $article = Article::query()->where('name', 'Planning a content calendar that survives launch week')->sole();
    $article->update(['visible_from' => now()->addYear(), 'visible_until' => now()->subDay()]);
    SeedBlogScreenshotFixtureAction::run();
    $freshArticle = $article->fresh();
    throw_unless($freshArticle instanceof Article, RuntimeException::class, 'The seeded Blog screenshot article could not be refreshed.');
    throw_unless($freshArticle->visible_from !== null, RuntimeException::class, 'The seeded Blog screenshot article has no visible_from timestamp.');
    expect($freshArticle->visible_from->isPast())->toBeTrue()->and($freshArticle->visible_until)->toBeNull();
    $this->get(blogSuppressedCaptureUrl('articles-admin-index'))->assertOk()->assertSee('Planning a content calendar');
    $formUrl = str_replace('{first-record}', (string) $article->id, blogSuppressedCaptureUrl('create-edit-article-form'));
    $this->get($formUrl)->assertOk()->assertSee('tags')->assertSee('Planning a content calendar');
    $this->get(blogSuppressedCaptureUrl('blog-admin-sidebar-menu-open'))->assertOk()->assertSee('Planning a content calendar')->assertSee('fi-topbar-open-collapse-sidebar-btn', false);
    auth()->logout();
    $this->get('http://' . $domain->domain . blogSuppressedCaptureUrl('blog-page-frontend-output'))->assertOk()->assertSee('Planning a content calendar');

    // Bug caught: the picture of the archive asked for a fixed month and answered 404 once the example articles had moved on.
    // The workbench loads its own routes first, and one of them answers every /screenshot-fixtures/blog/{screen}.
    require dirname(__DIR__, 4) . '/workbench/routes/screenshot-fixtures-runner-phase-c.php';
    require __DIR__ . '/../../workbench/routes/screenshot-fixtures.php';
    $newest = Article::query()->latest('visible_from')->firstOrFail()->visible_from;
    $this->get('http://' . $domain->domain . blogSuppressedCaptureUrl('archive-page-frontend-output'))
        ->assertRedirect('http://' . $domain->domain . '/blog/archives/' . $newest?->format('Y-m'));
});

function blogSuppressedCaptureUrl(string $key): string
{
    return ScreenshotManifest::captureUrl(__DIR__ . '/../../docs/screenshots.json', $key);
}
