<?php

declare(strict_types=1);

use Capell\Blog\Actions\CreateBlogDemoArticlesAction;
use Capell\Blog\Enums\BlogPageTypeEnum;
use Capell\Blog\Models\Article;
use Capell\Blog\Support\DemoArticles;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\LayoutBuilder\Actions\CreateHeroWidgetAction;
use Capell\LayoutBuilder\Actions\InstallPackageAction as LayoutBuilderInstallPackageAction;
use Capell\LayoutBuilder\Models\Widget;
use Capell\Tags\Models\Tag;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;

function blogDemoSite(): Site
{
    LayoutBuilderInstallPackageAction::run();
    CreateHeroWidgetAction::run();
    $site = Site::factory()->default()->withTranslations()->create(['name' => 'Our demo']);
    expect(Artisan::call('capell:blog-setup'))->toBe(0);

    return $site;
}

function runBlogDemo(): void
{
    expect(Artisan::call('capell:blog-demo'))->toBe(0);
}

function blogDemoWords(Article|Page $record): Translation
{
    $words = $record->translations()->oldest('id')->firstOrFail();
    assert($words instanceof Translation);

    return $words;
}

it('says there is nothing to fill, and fails, when no site exists', function (): void {
    $this->artisan('capell:blog-demo')
        ->expectsOutput('Starting blog demo content.')
        ->expectsOutput('No sites found. Skipping.')
        ->expectsOutput('Starting blog hero demo content.')
        ->expectsOutput('Unable to find any selected sites.')
        ->assertExitCode(Command::FAILURE);
});

it('gives the blog three published articles with fitting tags, and no filler', function (): void {
    $site = blogDemoSite();

    runBlogDemo();

    $articles = Article::query()->where('site_id', $site->id)->get();
    expect($articles->pluck('name')->all())->toBe(array_column(DemoArticles::all(), 'title'))
        ->and(Tag::query()->get()->pluck('name')->sort()->values()->all())
        ->toBe(['Computer help', 'Desks', 'Meeting rooms', 'Your first visit']);

    foreach ($articles as $article) {
        $words = blogDemoWords($article);
        expect($article->visible_from?->isPast())->toBeTrue()
            ->and($article->tags()->count())->toBeGreaterThan(0)
            ->and($words->content)->toContain('<h2>')->not->toMatch('/\b(capell|laravel|cms|lorem|demo)\b/i')
            ->and($words->getMeta('summary'))->toBeString()->not->toBeEmpty()
            ->and($article->getMeta('image_source.url'))->toStartWith('/vendor/capell-blog/demo-media/');
    }
});

it('never writes over an article that somebody changed, renamed or put in the bin', function (): void {
    blogDemoSite();
    runBlogDemo();
    [$changed, $renamed, $binned] = Article::query()->oldest('id')->get()->all();
    blogDemoWords($changed)->forceFill(['content' => '<p>Ours.</p>', 'meta->hero' => '<p>Our opening.</p>'])->save();
    $renamed->update(['name' => 'Our rooms', 'meta' => []]);
    $binned->delete();

    runBlogDemo();

    expect(Article::query()->withTrashed()->count())->toBe(3)
        ->and(blogDemoWords($changed))->content->toBe('<p>Ours.</p>')
        ->and(blogDemoWords($changed)->getMeta('hero'))->toBe('<p>Our opening.</p>')
        ->and($renamed->fresh()?->name)->toBe('Our rooms')
        ->and($binned->fresh()?->trashed())->toBeTrue();
});

it('does not bring a renamed or removed article back when the site has lost the record of the demo', function (): void {
    // Catches: the site form in the admin saving the site's admin data without the demo's mark, after which the
    // next run wrote again each article whose title it no longer found.
    $site = blogDemoSite();
    runBlogDemo();
    $renamed = Article::query()->oldest('id')->firstOrFail();
    $title = $renamed->name;
    $renamed->update(['name' => 'Our rooms']);
    $site->refresh()->forceFill(['admin' => ['require_translations' => ['en']]])->saveQuietly();

    runBlogDemo();

    expect(Article::query()->withTrashed()->count())->toBe(3)
        ->and(Article::query()->withTrashed()->where('name', $title)->exists())->toBeFalse()
        ->and($site->refresh()->admin)->toHaveKey('require_translations')->toHaveKey('blog_demo_articles');
});

it('keeps the other admin data of the site, also what was saved after the command read the site', function (): void {
    // Catches: the action writing the admin data from the copy of the site it was handed.
    $site = blogDemoSite();
    $early = Site::query()->findOrFail($site->id);
    Site::query()->whereKey($site->id)->firstOrFail()->forceFill(['admin' => ['timezone' => 'Europe/London']])->saveQuietly();

    CreateBlogDemoArticlesAction::run($early);

    expect($site->refresh()->admin)->toMatchArray(['timezone' => 'Europe/London'])->toHaveKey('blog_demo_articles')
        ->and($early->admin)->toEqual($site->admin);
});

it('leaves an article of somebody\'s own alone', function (): void {
    $site = blogDemoSite();
    $title = array_values(DemoArticles::all())[0]['title'];
    $own = Article::factory()->site($site)->withTranslations($site->languages, ['content' => '<p>Mine.</p>', 'meta' => ['hero' => '<p>My opening.</p>']])->create(['name' => $title]);

    runBlogDemo();

    expect(Article::query()->where('name', $title)->sole()->is($own))->toBeTrue()
        ->and(blogDemoWords($own))->content->toBe('<p>Mine.</p>')
        ->and(blogDemoWords($own)->getMeta('hero'))->toBe('<p>My opening.</p>');
});

it('never writes over the opening of the blog that somebody changed', function (): void {
    blogDemoSite();
    $blog = Page::query()->whereRelation('blueprint', 'key', BlogPageTypeEnum::Blog->value)->sole();
    runBlogDemo();
    expect(blogDemoWords($blog)->getMeta('hero'))->toBe('<p>' . __('capell-blog::generic.blog_intro') . '</p>');
    blogDemoWords($blog)->forceFill(['meta->hero' => '<p>Our news.</p>'])->save();
    $hero = Widget::query()->where('key', 'blog-hero')->sole();
    $hero->forceFill(['meta->background_color' => '#123456'])->save();

    runBlogDemo();

    expect(blogDemoWords($blog)->getMeta('hero'))->toBe('<p>Our news.</p>')
        ->and(data_get($hero->fresh()?->meta, 'background_color'))->toBe('#123456');
});
