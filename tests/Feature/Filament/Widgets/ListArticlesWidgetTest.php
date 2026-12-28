<?php

declare(strict_types=1);

use Capell\Blog\Filament\Widgets\ListArticlesFilamentWidget;
use Capell\Blog\Models\Article;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Database\Eloquent\Factories\Sequence;

use function Pest\Livewire\livewire;

uses(CreatesAdminUser::class)
    ->group('article');

it('renders the articles widget', function (): void {
    test()->actingAsAdmin();

    $language = Language::factory()->create();
    $site = Site::factory()->language($language)->withTranslations()->create();

    Page::factory()->site($site)->withTranslations()->create();

    Article::factory()->count(5)->site($site)->withTranslations()->sequence(fn (Sequence $sequence): array => ['name' => 'Widget article ' . $sequence->index])->create();

    livewire(ListArticlesFilamentWidget::class)
        ->assertOk()
        ->assertCountTableRecords(5);
});

/*
 * The widget is on no dashboard of Capell's own, so Shield knows no right for it and allowed everybody who was signed
 * in. It lists articles, so it asks what the list of articles asks.
 */
it('opens for the super admin, and stays closed to somebody who may not list articles', function (): void {
    test()->actingAsAdmin();

    expect(ListArticlesFilamentWidget::canView())->toBeTrue();

    test()->actingAs(test()->createUser());

    expect(ListArticlesFilamentWidget::canView())->toBeFalse();
});
