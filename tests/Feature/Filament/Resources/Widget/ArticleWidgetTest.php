<?php

declare(strict_types=1);

use Capell\Blog\Support\Creator\BlogCreator;
use Capell\LayoutBuilder\Filament\Resources\Widgets\Pages\CreateWidget;
use Capell\LayoutBuilder\Filament\Resources\Widgets\Pages\EditWidget;
use Capell\LayoutBuilder\Filament\Resources\Widgets\Pages\ListWidgets;
use Capell\LayoutBuilder\Models\Widget;
use Capell\Tests\Support\Concerns\CreatesAdminUser;

use function Pest\Laravel\assertDatabaseHas;
use function Pest\Livewire\livewire;

uses(CreatesAdminUser::class)
    ->group('widget');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

test('can create article widget type', function (): void {
    $newData = Widget::factory()->make();

    $typeCreator = new BlogCreator;

    $type = $typeCreator->createArticleWidgetType();

    livewire(ListWidgets::class)
        ->assertSuccessful()
        ->assertCountTableRecords(0);

    Widget::query()->create([
        'name' => $newData->name,
        'key' => str($newData->name)->slug()->toString(),
        'blueprint_id' => $type->id,
        'status' => true,
    ]);

    assertDatabaseHas(Widget::class, [
        'name' => $newData->name,
        'key' => str($newData->name)->slug()->toString(),
        'blueprint_id' => $type->id,
    ]);
});

test('an owner can create an article widget from the form', function (): void {
    $type = (new BlogCreator)->createArticleWidgetType();

    livewire(CreateWidget::class, ['type' => $type->getKey()])
        ->assertSuccessful()
        ->fillForm(['blueprint_id' => $type->getKey()])
        ->fillForm([
            'name' => 'Article body',
            'key' => 'article-body',
            'status' => true,
            'meta.with_author' => true,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $widget = Widget::query()->sole();

    expect($widget->only(['name', 'key', 'blueprint_id', 'status']))->toBe([
        'name' => 'Article body', 'key' => 'article-body', 'blueprint_id' => $type->id, 'status' => true,
    ])->and($widget->meta['with_author'] ?? null)->toBeTrue();
});

test('the article widget form asks for a name', function (): void {
    $type = (new BlogCreator)->createArticleWidgetType();

    livewire(CreateWidget::class, ['type' => $type->getKey()])
        ->fillForm(['blueprint_id' => $type->getKey()])
        ->fillForm(['name' => null])
        ->call('create')
        ->assertHasFormErrors(['name' => 'required']);

    expect(Widget::query()->count())->toBe(0);
});

test('can edit article widget', function (): void {
    $typeCreator = new BlogCreator;

    $type = $typeCreator->createArticleWidgetType();

    $newData = Widget::factory()->make();

    $widget = Widget::factory()->for($type)->create();

    livewire(EditWidget::class, [
        'record' => $widget->getRouteKey(),
    ])
        ->assertSuccessful()
        ->fillForm([
            'name' => $newData->name,
            'key' => $newData->key,
        ])
        ->assertSchemaStateSet([
            'name' => $newData->name,
            'key' => $newData->key,
        ])
        ->assertFormFieldExists('name')
        ->assertFormFieldExists('key')
        ->call('save')
        ->assertHasNoFormErrors();

    expect($widget->refresh())
        ->name->toBe($newData->name)
        ->key->toBe($newData->key);
});
