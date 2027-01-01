<?php

declare(strict_types=1);

use Capell\Blog\Filament\Resources\Articles\Pages\EditArticle;
use Capell\Blog\Models\Article;
use Capell\Tests\Support\Concerns\CreatesAdminUser;

use function Pest\Livewire\livewire;

uses(CreatesAdminUser::class)->group('page', 'article');

it('keeps what is stored with an article and not shown in its form', function (): void {
    test()->actingAsAdmin();
    $article = Article::factory()->withTranslations()->create(['name' => 'Before', 'meta' => ['kept_by' => 'an extension']]);

    livewire(EditArticle::class, ['record' => $article->getRouteKey()])
        ->fillForm(['name' => 'After'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($article->refresh()->name)->toBe('After')
        ->and($article->meta['kept_by'] ?? null)->toBe('an extension');
});
