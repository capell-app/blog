<?php

declare(strict_types=1);

use Capell\Admin\Filament\RelationManagers\EventSourcedHistoryRelationManager;
use Capell\Blog\Filament\Resources\Articles\Pages\EditArticle;
use Capell\Blog\Models\Article;
use Capell\Core\EventSourcing\Actions\RecordPageVersionAction;
use Capell\Core\EventSourcing\Enums\PageVersionSource;
use Capell\Core\EventSourcing\Rollback\RollbackPreviewData;
use Capell\Core\Models\PageRevision;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

uses(CreatesAdminUser::class)->group('article');

beforeEach(fn () => test()->actingAsAdmin());

it('brings back the old address of an article when ticked', function (): void {
    $article = Article::factory()->withTranslations()->createOne();
    $words = $article->translations()->firstOrFail();
    $words->update(['meta' => [...(array) $words->meta, 'slug' => 'old-news']]);
    defer()->invoke();
    RecordPageVersionAction::run($article->refresh(), PageVersionSource::Edit);
    $version = PageRevision::query()->where('page_uuid', $article->uuid)->orderByDesc('version')->firstOrFail();
    $old = $article->pageUrls()->whereNull('type')->sole()->url;
    $words->refresh()->update(['meta' => [...(array) $words->meta, 'slug' => 'new-news']]);
    defer()->invoke();
    RecordPageVersionAction::run($article->refresh(), PageVersionSource::Edit);

    Livewire::test(EventSourcedHistoryRelationManager::class, ['ownerRecord' => $article->fresh(), 'pageClass' => EditArticle::class])
        ->callAction(TestAction::make('rollback')->table($version), ['restore_address' => true])
        ->assertDispatched('page-version-restored');

    expect($article->pageUrls()->whereNull('type')->sole()->url)->toBe($old);
})->skip(! property_exists(RollbackPreviewData::class, 'oldAddresses'), 'This Core has no box to tick.');
