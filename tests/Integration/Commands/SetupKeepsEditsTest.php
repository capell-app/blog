<?php

declare(strict_types=1);

use Capell\Admin\Events\ServingAdmin;
use Capell\Blog\Actions\CreateBlogPagesAction;
use Capell\Blog\Enums\BlogLayoutEnum;
use Capell\Blog\Enums\BlogPageTypeEnum;
use Capell\Core\Enums\LayoutEnum;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\LayoutBuilder\Actions\CreateHeroWidgetAction;
use Capell\LayoutBuilder\Actions\InstallPackageAction as LayoutBuilderInstallPackageAction;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\Creator\InstalledRecord;
use Capell\LayoutBuilder\Support\Widgets\SampleWidget;
use Filament\Notifications\Notification;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;

beforeEach(function (): void {
    LayoutBuilderInstallPackageAction::run();
    CreateHeroWidgetAction::run();
    Site::factory()->default()->withTranslations()->create();
});

/** @return list<string> */
function blogSetupLayoutKeys(): array
{
    return array_map(static fn (BlogLayoutEnum $key): string => $key->value, BlogLayoutEnum::cases());
}

function runBlogSetup(): string
{
    expect(Artisan::call('capell:blog-setup'))->toBe(0);

    return Artisan::output();
}

function blogSetupLayout(string $key): Layout
{
    return Layout::query()->where('key', $key)->sole();
}

function blogSetupWidget(string $key): Widget
{
    return Widget::query()->where('key', $key)->sole();
}

it('leaves a rearranged layout alone when setup runs again', function (string $key): void {
    runBlogSetup();
    $ours = ['main' => ['meta' => ['colspan' => 12], 'widgets' => [['widget_key' => 'page-slot', 'occurrence' => 1]]]];
    blogSetupLayout($key)->update(['containers' => $ours]);
    $stored = blogSetupLayout($key)->containers;

    $output = runBlogSetup();

    expect(blogSetupLayout($key)->containers)->toBe($stored)
        ->and($output)->toContain('Left 1 layout as it is')
        ->toContain((string) blogSetupLayout($key)->name);
})->with(fn (): array => blogSetupLayoutKeys());

it('leaves changed sections alone when setup runs again', function (): void {
    runBlogSetup();
    $latest = blogSetupWidget('latest-articles');
    $latest->forceFill(['name' => 'Our news', 'meta->limit' => 3])->save();
    $hero = blogSetupWidget('blog-hero');
    $hero->forceFill(['meta->background_color' => '#123456'])->save();
    $content = blogSetupWidget('blog-page-content');
    $content->forceFill(['meta->show_page_title' => true])->save();
    $shared = blogSetupWidget('page-content');
    $shared->forceFill(['meta->margin' => ['none']])->save();

    $output = runBlogSetup();

    expect(blogSetupWidget('latest-articles')->name)->toBe('Our news')
        ->and(data_get(blogSetupWidget('latest-articles')->meta, 'limit'))->toBe(3)
        ->and(data_get(blogSetupWidget('blog-hero')->meta, 'background_color'))->toBe('#123456')
        ->and(data_get(blogSetupWidget('blog-page-content')->meta, 'show_page_title'))->toBeTrue()
        ->and(data_get(blogSetupWidget('page-content')->meta, 'margin'))->toBe(['none'])
        ->and($output)->toContain('Left 3 sections as they are')
        ->toContain('Our news');
});

it('leaves the layout, the name and the settings chosen for a blog page alone', function (): void {
    runBlogSetup();
    $ours = Layout::factory()->create(['key' => 'our-own-layout']);
    $pages = Page::query()->whereRelation('blueprint', fn ($query) => $query->whereIn('key', [
        BlogPageTypeEnum::Blog->value,
        BlogPageTypeEnum::Tag->value,
        BlogPageTypeEnum::Author->value,
    ]))->get();
    expect($pages)->toHaveCount(3);
    $pages->each(fn (Page $page): bool => $page->update(['name' => 'Ours ' . $page->id, 'layout_id' => $ours->id, 'meta' => [...$page->meta ?? [], 'with_image' => false]]));
    $type = Blueprint::query()->pageType()->where('key', BlogPageTypeEnum::Blog->value)->sole();
    assert($type instanceof Blueprint);
    $type->forceFill(['meta->limit' => 4])->save();

    runBlogSetup();

    $pages->each(function (Page $page) use ($ours): void {
        expect($page->refresh()->layout_id)->toBe($ours->id)
            ->and($page->name)->toBe('Ours ' . $page->id)
            ->and(data_get($page->meta, 'with_image'))->toBeFalse();
    });
    $type->refresh();
    expect(data_get($type->meta, 'limit'))->toBe(4);
});

it('does not put a removed widget back in the sidebar of the default and results layouts', function (): void {
    runBlogSetup();

    foreach ([LayoutEnum::Default->value, LayoutEnum::Results->value] as $key) {
        blogSetupLayout($key)->forceFill(['containers->sidebar->widgets' => []])->save();
    }

    runBlogSetup();

    expect(data_get(blogSetupLayout(LayoutEnum::Default->value)->containers, 'sidebar.widgets'))->toBe([])
        ->and(data_get(blogSetupLayout(LayoutEnum::Results->value)->containers, 'sidebar.widgets'))->toBe([]);
});

it('counts a setup without a record as changed', function (): void {
    runBlogSetup();
    Layout::query()->get()->each(fn (Layout $layout): bool => $layout->update([
        'admin' => array_filter(Arr::except($layout->admin ?? [], ['demo_fingerprint'])),
        'containers' => $layout->key === BlogLayoutEnum::Archives->value ? ['main' => ['widgets' => []]] : $layout->containers,
    ]));

    $output = runBlogSetup();

    expect(data_get(blogSetupLayout(BlogLayoutEnum::Archives->value)->containers, 'main.widgets'))->toBe([])
        ->and($output)->toContain('Left ' . count(blogSetupLayoutKeys()) . ' layouts as they are');
});

it('keeps the layout of one site when blog pages are made for another', function (): void {
    runBlogSetup();
    blogSetupLayout(BlogLayoutEnum::BlogPage->value)->update(['name' => 'Our blog']);

    CreateBlogPagesAction::run(Site::factory()->withTranslations()->create());

    expect(blogSetupLayout(BlogLayoutEnum::BlogPage->value)->name)->toBe('Our blog');
});

it('writes a layout or section again that nobody changed, and has nothing to say then', function (): void {
    runBlogSetup();
    $blog = blogSetupLayout(BlogLayoutEnum::BlogPage->value);
    $sample = $blog->containers;
    // As an older version of Blog wrote them.
    InstalledRecord::record($blog->forceFill(['containers' => ['main' => ['widgets' => []]]]));
    $latest = blogSetupWidget('latest-articles');
    InstalledRecord::record($latest->forceFill(['meta->limit' => 5]), InstalledRecord::SETUP);

    $output = runBlogSetup();

    expect(blogSetupLayout(BlogLayoutEnum::BlogPage->value)->containers)->toBe($sample)
        ->and(data_get(blogSetupWidget('latest-articles')->meta, 'limit'))->toBe(6)
        ->and($output)->not->toContain('Left ');
});

it('keeps the sections of a blog available to every page', function (): void {
    runBlogSetup();

    // Catches: Latest articles missing from Add widget, because it was recorded as part of a sample.
    expect(Widget::query()->get()->filter(SampleWidget::isRecorded(...))->pluck('key')->all())->toBe([]);
});

it('keeps the slides somebody placed on a blog page', function (): void {
    runBlogSetup();
    $page = Page::query()->whereRelation('blueprint', 'key', BlogPageTypeEnum::Blog->value)->sole();
    $slide = blogSetupWidget('blog-hero')->assets()->create([
        'pageable_id' => $page->id,
        'pageable_type' => $page->getMorphClass(),
        'container' => 'hero',
        'occurrence' => 1,
        'asset_id' => $page->id,
        'asset_type' => $page->getMorphClass(),
    ]);

    runBlogSetup();

    expect($slide->fresh())->not->toBeNull();
});

it('finds a blog page again on whatever layout somebody put it', function (bool $isRecorded): void {
    runBlogSetup();
    $ours = Layout::factory()->create(['key' => 'our-own-layout']);
    $blog = Page::query()->whereRelation('blueprint', 'key', BlogPageTypeEnum::Blog->value)->sole();
    $pages = Page::query()->whereKey($blog->id)->orWhereDescendantOf($blog)->get();
    expect($pages)->toHaveCount(6);
    Page::query()->whereKey($pages->modelKeys())->update(['layout_id' => $ours->id, ...($isRecorded ? [] : ['admin' => null])]);

    if ($isRecorded) {
        // With the mark, not even the address has to be the one it had.
        foreach (Translation::query()->where('translatable_type', $blog->getMorphClass())->whereIn('translatable_id', $pages->modelKeys())->get() as $words) {
            $words->forceFill(['meta' => [...($words->meta ?? []), 'slug' => 'ours-' . $words->id]])->saveQuietly();
        }
    }

    runBlogSetup();

    expect(Page::query()->whereKey($blog->id)->orWhereDescendantOf($blog)->pluck('layout_id', 'id')->all())
        ->toBe(array_fill_keys($pages->modelKeys(), $ours->id));
})->with(['recorded' => true, 'from before the record' => false]);

it('leaves a blog page on the results layout when somebody put it there', function (): void {
    runBlogSetup();
    $this->travel(1)->minutes();
    $results = blogSetupLayout(LayoutEnum::Results->value);
    $pages = Page::query()->whereRelation('blueprint', fn ($query) => $query->whereIn('key', [
        BlogPageTypeEnum::Blog->value,
        BlogPageTypeEnum::Tag->value,
        BlogPageTypeEnum::Author->value,
    ]))->get();
    $pages->each(fn (Page $page): bool => $page->update(['layout_id' => $results->id]));

    runBlogSetup();

    expect($pages)->toHaveCount(3)
        ->and($pages->map(fn (Page $page): ?int => $page->refresh()->layout_id)->unique()->all())->toBe([$results->id]);
});

it('writes a section whole again after a setup that stopped halfway', function (): void {
    Translation::creating(function (Translation $words): void {
        throw_if($words->title === __('capell-blog::generic.latest_articles'), RuntimeException::class, 'Stopped.');
    });
    expect(fn (): string => runBlogSetup())->toThrow(RuntimeException::class, 'Stopped.');
    Translation::flushEventListeners();
    Translation::clearBootedModels();

    $output = runBlogSetup();

    expect(blogSetupWidget('latest-articles')->translations()->count())->toBeGreaterThan(0)
        ->and($output)->not->toContain('Left ');
});

it('says in the admin what it kept when the pages of a new site are made', function (): void {
    runBlogSetup();
    event(new ServingAdmin);
    $makePages = CapellCore::getDefaultPage('blog')->callback;
    throw_unless($makePages instanceof Closure, RuntimeException::class, 'Blog offers no default page.');
    [$second, $third] = [Site::factory()->withTranslations()->create(), Site::factory()->withTranslations()->create()];
    $makePages($second, $second->languages);
    Notification::assertNotNotified();
    blogSetupWidget('latest-articles')->forceFill(['name' => 'Our <b>news</b>'])->save();

    $makePages($third, $third->languages);

    Notification::assertNotified(
        Notification::make('blog-setup-kept')
            ->info()
            ->title(__('capell-blog::messages.setup_kept_changes'))
            ->body('Left 1 section as it is, because it was changed or nothing records what was installed: Our &lt;b&gt;news&lt;/b&gt;.')
            ->persistent(),
    );
});

/*
 * Bug caught: adding Blog to a site put its cards on the pages that somebody had finished, through the layouts they use.
 */
it('leaves the layouts a site has already as they are when Blog is added, and offers its cards to choose', function (): void {
    $finished = [
        LayoutEnum::Default->value => ['main' => ['meta' => ['colspan' => 12], 'widgets' => [['widget_key' => 'page-content', 'occurrence' => 1]]]],
        LayoutEnum::Results->value => ['main' => ['meta' => ['colspan' => 12], 'widgets' => [['widget_key' => 'page-slot', 'occurrence' => 1]]]],
    ];

    foreach ($finished as $key => $containers) {
        Layout::query()->where('key', $key)->delete();
        Layout::factory()->create(['key' => $key, 'containers' => $containers]);
    }

    $stored = Layout::query()->whereIn('key', array_keys($finished))->orderBy('id')->get()->toArray();

    runBlogSetup();
    runBlogSetup();

    expect(Layout::query()->whereIn('key', array_keys($finished))->orderBy('id')->get()->toArray())->toBe($stored)
        ->and(Widget::query()->whereIn('key', ['latest-articles', 'popular-articles', 'archives', 'tags'])->where('status', true)->count())->toBe(4);
});

it('keeps the cards that an earlier release put beside the pages of a site', function (): void {
    runBlogSetup();
    $sidebar = ['meta' => ['colspan' => 3], 'widgets' => [['widget_key' => 'latest-articles', 'occurrence' => 1, 'meta' => ['hide_no_results' => true]]]];
    blogSetupLayout(LayoutEnum::Default->value)->update(['containers' => ['main' => ['meta' => ['colspan' => 9], 'widgets' => []], 'sidebar' => $sidebar]]);
    $stored = blogSetupLayout(LayoutEnum::Default->value)->containers;

    runBlogSetup();

    expect(blogSetupLayout(LayoutEnum::Default->value)->containers)->toBe($stored);
});
