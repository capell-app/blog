<?php

declare(strict_types=1);

use Capell\Admin\Filament\RelationManagers\EventSourcedHistoryRelationManager;
use Capell\Blog\Filament\Resources\Articles\Pages\EditArticle;
use Capell\Blog\Models\Article;
use Capell\Core\Events\FrontendSurrogateKeysInvalidated;
use Capell\Core\EventSourcing\Aggregates\PageAggregate;
use Capell\Core\EventSourcing\Rollback\Actions\ApplyRollbackAction;
use Capell\Core\EventSourcing\Rollback\RollbackService;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\Tags\Models\Tag;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;

uses(CreatesAdminUser::class)->group('article');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

it('records one version for each save of an article and restores its words, settings and tags', function (): void {
    $article = Article::factory()->withTranslations()->createOne(['name' => 'First name']);
    [$kept, $deleted, $later] = Tag::factory()->count(3)->create(['site_id' => $article->site_id])->all();
    $article->tags()->sync([$kept->getKey(), $deleted->getKey()]);

    $save = function (string $name, string $title) use ($article): void {
        $editor = Livewire::test(EditArticle::class, ['record' => $article->getRouteKey()]);
        $key = array_key_first($editor->get('data.translations'));
        $editor->set('data.name', $name)->set("data.translations.{$key}.title", $title)->call('save')->assertHasNoFormErrors();
    };
    $save('First name', 'First title');
    $first = $article->pageRevisions()->max('version');
    $save('Second name', 'Second title');

    // The first save also keeps the article as it was before it.
    expect($article->pageRevisions()->count())->toBe(3)
        ->and(EventSourcedHistoryRelationManager::canViewForRecord($article, EditArticle::class))->toBeTrue();

    $article->refresh()->tags()->sync([$later->getKey()]);
    $deleted->delete();
    Event::fake([FrontendSurrogateKeysInvalidated::class]);

    resolve(RollbackService::class)->apply($article->refresh(), (int) $first);

    expect($article->refresh()->name)->toBe('First name')
        ->and($article->translations()->firstOrFail()->title)->toBe('First title')
        ->and($article->tags()->allRelatedIds()->all())->toBe([$kept->getKey()])
        ->and($article->pageUrls()->count())->toBe(1)
        // Its tags were changed without a save, so Core may first keep those in a version of their own.
        ->and($article->pageRevisions()->where('is_rollback', true)->count())->toBe(1);
    Event::assertDispatched(FrontendSurrogateKeysInvalidated::class, fn (FrontendSurrogateKeysInvalidated $event): bool => in_array('page-' . $article->getKey(), $event->surrogateKeys, true));
});

it('keeps the words, address and tags of an article when the version has none', function (): void {
    // Bug caught: the versions of an article's copy in a workspace were saved without them, and restoring one took the tags off.
    $article = Article::factory()->withTranslations()->createOne(['name' => 'Now', 'visible_from' => now()->subMonth()->startOfDay()]);
    $article->tags()->sync(Tag::factory()->count(2)->create(['site_id' => $article->site_id])->modelKeys());
    $article->refresh()->load(['translations', 'pageUrls'])->save();
    $state = $article->eventSourcedSerializer()->capture($article->refresh());
    PageAggregate::retrieve($article->uuid)
        ->recordRevision([...$state, 'attributes' => [...$state['attributes'], 'name' => 'Earlier'], 'translations' => [], 'pageUrls' => [], 'tags' => []])
        ->persist();

    ApplyRollbackAction::run($article, resolve(RollbackService::class)->currentVersion($article->uuid), acceptPartial: true);

    expect($state['translations'])->toHaveCount(1)
        ->and($state['pageUrls'])->toHaveCount(1)
        ->and($state['tags'])->toHaveCount(2)
        ->and($article->eventSourcedSerializer()->capture($article->refresh()))->toEqual([...$state, 'attributes' => [...$state['attributes'], 'name' => 'Earlier']]);
});

it('shows the versions under History in the editor', function (): void {
    $article = Article::factory()->withTranslations()->createOne(['visible_from' => PublishSentinel::draftValue()]);
    Livewire::test(EditArticle::class, ['record' => $article->getRouteKey()])->call('save')
        ->assertActionVisible(EditArticle::VERSION_HISTORY_ACTION);

    Livewire::test(EventSourcedHistoryRelationManager::class, ['ownerRecord' => $article->refresh(), 'pageClass' => EditArticle::class])
        ->assertCanSeeTableRecords($article->pageRevisions()->get());
});
