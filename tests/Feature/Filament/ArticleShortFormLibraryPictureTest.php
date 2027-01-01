<?php

declare(strict_types=1);

use Capell\Blog\Filament\Configurators\Articles\ArticlePageConfigurator;
use Capell\Blog\Models\Article;
use Capell\Tests\Fixtures\ShortRecordForm;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;

require_once dirname(__DIR__, 5) . '/tests/Packages/Support/LibraryPictureSupport.php';

uses(CreatesAdminUser::class);

it('keeps the picture chosen in the short form of an article, beside the settings that this form does not show', function (): void {
    $this->actingAsAdmin();
    pickPicturesFromLibrary();
    $picture = pictureFromLibrary('lighthouse');
    $article = Article::factory()->withTranslations()->create(['meta' => ['image_source' => ['type' => 'media'], 'hide_from_menu' => true]])->refresh();

    Livewire::test(ShortRecordForm::class, ['record' => $article, 'configurator' => ArticlePageConfigurator::class])
        ->set('data.meta.image_id', pickedPicture($picture))
        ->call('save')
        ->assertHasNoErrors();

    expect($article->refresh()->meta)->toMatchArray(['image_id' => $picture, 'hide_from_menu' => true]);
});
