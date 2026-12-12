<?php

declare(strict_types=1);

use Capell\Admin\Filament\Livewire\PageScratchDraftPanel;
use Capell\Blog\Filament\Resources\Articles\Pages\EditArticle;
use Capell\Blog\Models\Article;
use Capell\Core\Actions\EditorScratchDrafts\SaveEditorScratchDraftAction;
use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Models\Page;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Contracts\Auth\Authenticatable;

use function Pest\Livewire\livewire;

uses(CreatesAdminUser::class)->group('page', 'article');

function currentEditor(): Authenticatable
{
    $user = auth()->user();
    assert($user instanceof Authenticatable);

    return $user;
}

beforeEach(function (): void {
    test()->actingAsAdmin();
});

test('changing the article form keeps the unsaved changes as a recovery draft', function (): void {
    $article = Article::factory()->withTranslations()->create();

    livewire(EditArticle::class, ['record' => $article->getRouteKey()])
        ->set('data.name', 'Unsaved headline');

    $draft = EditorScratchDraft::query()->sole();

    expect($draft->record_type)->toBe($article->getMorphClass())
        ->and($draft->record_id)->toBe($article->getKey())
        ->and($draft->payload['name'])->toBe('Unsaved headline')
        ->and($article->refresh()->name)->not->toBe('Unsaved headline');
});

test('reopening the article offers the earlier unsaved changes', function (): void {
    $article = Article::factory()->withTranslations()->create();
    SaveEditorScratchDraftAction::run(
        record: $article,
        user: currentEditor(),
        locale: app()->getLocale(),
        context: 'page-editor:earlier-tab',
        payload: ['name' => 'Left behind'],
    );

    livewire(EditArticle::class, ['record' => $article->getRouteKey()])->assertSeeHtml('capell-admin-page-scratch-draft-panel');
});

test('restoring puts the unsaved changes back into the article form', function (): void {
    $article = Article::factory()->withTranslations()->create();
    $draft = SaveEditorScratchDraftAction::run(
        record: $article,
        user: currentEditor(),
        locale: app()->getLocale(),
        context: 'page-editor:earlier-tab',
        payload: ['name' => 'Left behind'],
    );

    livewire(EditArticle::class, ['record' => $article->getRouteKey()])
        ->dispatch('page-scratch-draft-restored', pageId: $article->getKey(), data: $draft->payload, draftId: $draft->id, revision: $draft->revision, contentHash: $draft->content_hash)
        ->assertSet('data.name', 'Left behind');
});

test('an article panel shows the article draft, never the draft of a page with the same id', function (): void {
    $article = Article::factory()->withTranslations()->create();
    $page = Page::factory()->withTranslations()->create(['id' => $article->getKey()]);
    $user = currentEditor();
    SaveEditorScratchDraftAction::run(record: $page, user: $user, locale: app()->getLocale(), context: 'page-editor:other', payload: ['name' => 'Page draft']);

    livewire(PageScratchDraftPanel::class, ['pageId' => $article->getKey(), 'recordClass' => Article::class])
        ->assertDontSee('Restore changes');

    SaveEditorScratchDraftAction::run(record: $article, user: $user, locale: app()->getLocale(), context: 'page-editor:other', payload: ['name' => 'Article draft']);

    livewire(PageScratchDraftPanel::class, ['pageId' => $article->getKey(), 'recordClass' => Article::class])
        ->assertSee('Restore changes');
});

test('saving the article discards its recovery draft, so the panel has nothing to offer', function (): void {
    $article = Article::factory()->withTranslations()->create();

    $editor = livewire(EditArticle::class, ['record' => $article->getRouteKey()])
        ->set('data.name', 'Saved headline');

    expect(EditorScratchDraft::query()->count())->toBe(1);

    $editor->call('save')
        ->assertHasNoFormErrors();

    expect(EditorScratchDraft::query()->count())->toBe(0)
        ->and($article->refresh()->name)->toBe('Saved headline');

    livewire(PageScratchDraftPanel::class, ['pageId' => $article->getKey(), 'recordClass' => Article::class])
        ->assertDontSee('Restore changes');
});
