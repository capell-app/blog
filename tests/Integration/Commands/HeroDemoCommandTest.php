<?php

declare(strict_types=1);

use Capell\Blog\Enums\BlogLayoutEnum;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\LayoutBuilder\Actions\CreateHeroWidgetAction;
use Capell\LayoutBuilder\Actions\InstallPackageAction as LayoutBuilderInstallPackageAction;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;

describe('capell:hero-demo command', function (): void {
    it('creates blog hero demo content for selected sites', function (): void {
        $site = Site::factory()->withTranslations()->create(['name' => 'Hero Demo Site']);
        $layout = Layout::factory()->create();
        $blogType = Blueprint::factory()->page()->create(['key' => 'blog']);

        Page::factory()
            ->site($site)
            ->layout($layout)
            ->for($blogType, 'blueprint')
            ->withTranslations()
            ->create(['name' => 'Blog']);

        $this->artisan('capell:hero-demo', [
            '--sites' => 'Hero Demo Site',
        ])
            ->expectsOutput('[1/1] Creating blog hero demo content for "Hero Demo Site".')
            ->expectsOutput('Demo hero content has been successfully created for site: Hero Demo Site')
            ->assertSuccessful();
    });

    it('leaves a hero text that somebody wrote alone, and fills an empty one', function (): void {
        $site = Site::factory()->withTranslations()->create(['name' => 'Our Site']);
        $blogType = Blueprint::factory()->page()->create(['key' => 'blog']);
        $page = Page::factory()
            ->site($site)
            ->layout(Layout::factory()->create())
            ->for($blogType, 'blueprint')
            ->withTranslations()
            ->create(['name' => 'Blog']);
        $words = $page->translations()->firstOrFail();
        $words->forceFill(['meta' => [...($words->meta ?? []), 'hero' => '<p>Ours.</p>', 'hero_title' => 'Our journal']])->save();

        $this->artisan('capell:hero-demo', ['--sites' => 'Our Site'])->assertSuccessful();

        expect($words->refresh()->meta)->toMatchArray(['hero' => '<p>Ours.</p>', 'hero_title' => 'Our journal']);

        $words->forceFill(['meta' => [...$words->meta, 'hero' => null]])->save();

        $this->artisan('capell:hero-demo', ['--sites' => 'Our Site'])->assertSuccessful();

        expect($words->refresh()->meta)->toMatchArray(['hero_title' => 'Our journal'])
            ->and(data_get($words->meta, 'hero'))->toContain('<p>');
    });

    it('keeps the hero settings and the slides of every site, and says so', function (string $command): void {
        LayoutBuilderInstallPackageAction::run();
        CreateHeroWidgetAction::run();
        $first = Site::factory()->default()->withTranslations()->create(['name' => 'First Site']);
        $second = Site::factory()->withTranslations()->create(['name' => 'Second Site']);
        $this->artisan('capell:blog-setup')->assertSuccessful();
        $this->artisan('capell:hero-demo')->assertSuccessful();
        $slides = heroDemoSlides($first);
        expect($slides)->toHaveCount(1)->and(heroDemoSlides($second))->toHaveCount(1);
        $ours = $slides->sole();
        $section = heroDemoSection($ours);
        $section->update(['name' => 'Our slide']);
        Translation::query()->whereMorphedTo('translatable', $section)->update(['title' => 'Our words']);
        $added = $ours->replicate()->fill(['order' => 2]);
        $added->asset()->associate(tap($section->replicate()->fill(['name' => 'Second slide']))->save());
        $added->save();
        Widget::query()->where('key', 'blog-hero')->sole()->forceFill(['name' => 'Our hero', 'meta->background_color' => '#123456'])->save();
        Widget::query()->where('key', 'article-hero')->sole()->forceFill(['meta->height' => 'large'])->save();

        expect(Artisan::call($command))->toBe(0);
        $output = Artisan::output();

        $hero = Widget::query()->where('key', 'blog-hero')->sole();
        $names = heroDemoSlides($first)->map(fn (WidgetAsset $slide): mixed => $slide->asset?->getAttribute('name'))->all();
        expect($hero->name)->toBe('Our hero')
            ->and(data_get($hero->meta, 'background_color'))->toBe('#123456')
            ->and(data_get(Widget::query()->where('key', 'article-hero')->sole()->meta, 'height'))->toBe('large')
            ->and($names)->toBe(['Our slide', 'Second slide'])
            ->and(Translation::query()->whereMorphedTo('translatable', $section)->get()->pluck('title')->unique()->all())->toBe(['Our words'])
            ->and(heroDemoSlides($second))->toHaveCount(1)
            ->and($output)->toContain('Left 2 sections as they are')->toContain('Our hero')
            ->toContain('Left 1 page as it is');
    })->with(['capell:hero-demo', 'capell:blog-demo']);

    it('does not put back a slide somebody removed, and has nothing to say about what nobody changed', function (): void {
        LayoutBuilderInstallPackageAction::run();
        CreateHeroWidgetAction::run();
        $site = Site::factory()->default()->withTranslations()->create(['name' => 'Our Site']);
        $this->artisan('capell:blog-setup')->assertSuccessful();
        $this->artisan('capell:hero-demo')->assertSuccessful();

        expect(Artisan::call('capell:hero-demo'))->toBe(0)
            ->and(Artisan::output())->not->toContain('Left ')
            ->and(heroDemoSlides($site))->toHaveCount(1);

        heroDemoSlides($site)->sole()->delete();

        expect(Artisan::call('capell:hero-demo'))->toBe(0)
            ->and(Artisan::output())->toContain('Left 1 page as it is')
            ->and(heroDemoSlides($site))->toHaveCount(0);
    });

    it('leaves a blog layout that somebody arranged without a hero', function (): void {
        LayoutBuilderInstallPackageAction::run();
        CreateHeroWidgetAction::run();
        $site = Site::factory()->default()->withTranslations()->create(['name' => 'Our Site']);
        $this->artisan('capell:blog-setup')->assertSuccessful();
        $layout = Layout::query()->where('key', BlogLayoutEnum::BlogPage->value)->sole();
        $layout->update(['containers' => ['main' => ['widgets' => [['widget_key' => 'page-slot', 'occurrence' => 1]]]]]);

        expect(Artisan::call('capell:hero-demo'))->toBe(0)
            ->and(Artisan::output())->toContain('Left 1 layout as it is')
            ->and($layout->refresh()->widgets)->toBe(['page-slot'])
            ->and(heroDemoSlides($site))->toHaveCount(0);
    });
});

/** @return Collection<int, WidgetAsset> */
function heroDemoSlides(Site $site): Collection
{
    $page = Page::query()->where('site_id', $site->id)->whereRelation('blueprint', 'key', 'blog')->sole();

    return WidgetAsset::query()->whereMorphedTo('pageable', $page)->with('asset')->orderBy('order')->orderBy('id')->get();
}

function heroDemoSection(WidgetAsset $slide): Model
{
    $section = $slide->asset;
    throw_unless($section instanceof Model, RuntimeException::class, 'The slide holds no section.');

    return $section;
}
