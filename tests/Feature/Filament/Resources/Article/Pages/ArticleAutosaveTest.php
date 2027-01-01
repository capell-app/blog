<?php

declare(strict_types=1);

use Capell\Admin\Filament\Livewire\PageScratchDraftPanel;
use Capell\Blog\Filament\Resources\Articles\Pages\EditArticle;
use Capell\Blog\Models\Article;
use Capell\Core\Actions\EditorScratchDrafts\SaveEditorScratchDraftAction;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\TypedWords;
use Filament\Facades\Filament;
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

    expect(TypedWords::of($article)?->payload['name'] ?? null)->toBe('Unsaved headline')
        // Nobody else gets them before Save draft.
        ->and(PageDraft::of($article))->toBeNull()
        ->and($article->refresh()->name)->not->toBe('Unsaved headline');
});

test('reopening the article offers the earlier unsaved changes, once and above the form', function (): void {
    // The admin panel puts the question above the form once it has started, as it has for a person.
    Filament::bootCurrentPanel();
    $article = Article::factory()->withTranslations()->create();
    livewire(EditArticle::class, ['record' => $article->getRouteKey()])->set('data.name', 'Left behind')->call('autosave');

    $html = livewire(EditArticle::class, ['record' => $article->getRouteKey()])->html();

    expect(substr_count($html, 'data-unsaved-changes'))->toBe(1)
        ->and(strpos($html, 'data-unsaved-changes'))->toBeLessThan((int) strpos($html, 'id="form"'));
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
        ->assertDontSeeHtml('data-unsaved-changes');

    SaveEditorScratchDraftAction::run(record: $article, user: $user, locale: app()->getLocale(), context: 'page-editor:other', payload: ['name' => 'Article draft']);

    livewire(PageScratchDraftPanel::class, ['pageId' => $article->getKey(), 'recordClass' => Article::class])
        ->assertSeeHtml('data-unsaved-changes');
});

test('saving the article discards its recovery draft, so the panel has nothing to offer', function (): void {
    $article = Article::factory()->withTranslations()->create();

    $editor = livewire(EditArticle::class, ['record' => $article->getRouteKey()])
        ->set('data.name', 'Saved headline');

    expect(TypedWords::of($article))->not->toBeNull();

    $editor->call('save')
        ->assertHasNoFormErrors();

    expect(TypedWords::of($article))->toBeNull()
        ->and($article->refresh()->name)->toBe('Saved headline');

    livewire(PageScratchDraftPanel::class, ['pageId' => $article->getKey(), 'recordClass' => Article::class])
        ->assertDontSeeHtml('data-unsaved-changes');
});
