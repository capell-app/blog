<?php

declare(strict_types=1);

use Capell\Blog\Models\Article;
use Capell\Core\Models\Site;
use Capell\Navigation\Filament\Resources\Navigations\Pages\CreateNavigation;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Select;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

it('never lets the menu item picker render an article name or a forged id as HTML', function (): void {
    test()->actingAsAdmin();
    $site = Site::factory()->withTranslations()->create();
    $name = '<img src=x onerror=alert(1)> news';
    $article = Article::factory()->site($site)->create(['name' => $name]);
    $field = 'navigationTypeFields.data.pageable_id';
    $type = $article->getMorphClass();

    $component = Livewire::test(CreateNavigation::class)
        ->fillForm(['name' => 'Main menu', 'site_id' => $site->getKey()])
        ->mountAction(TestAction::make('add')->schemaComponent('items', schema: 'form'))
        ->fillForm(['data' => ['pageable_type' => $type, 'pageable_id' => $article->getKey()]])
        ->assertFormFieldExists($field, fn (Select $select): bool => ! $select->isHtmlAllowed()
            && collect($select->getOptions())->get($article->getKey()) === $name
            && collect($select->getSearchResults('news'))->get($article->getKey()) === $name
            && $select->getOptionLabel() === $name);

    $component->fillForm(['data' => ['pageable_type' => $type, 'pageable_id' => '<img src=y onerror=alert(2)>']])
        ->assertFormFieldExists($field, fn (Select $select): bool => ! $select->isHtmlAllowed());
});
