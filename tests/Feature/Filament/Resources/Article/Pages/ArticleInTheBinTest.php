<?php

declare(strict_types=1);

use Capell\Blog\Filament\Resources\Articles\Pages\EditArticle;
use Capell\Blog\Filament\Resources\Articles\Pages\ListArticles;
use Capell\Blog\Models\Article;
use Capell\Core\Events\PageDeleted;
use Capell\Core\Events\PageSaved;
use Capell\Tags\Enums\TagTypeEnum;
use Capell\Tags\Models\Tag;
use Capell\Tags\Models\Taggable;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\Event;

use function Pest\Livewire\livewire;

uses(CreatesAdminUser::class)->group('page', 'article');

beforeEach(function (): void {
    test()->actingAsAdmin();
    $this->tag = Tag::factory()->type(TagTypeEnum::Page)->createOne();
    $this->articles = Article::factory()->count(2)->hasAttached($this->tag)->withTranslations()->create();
});

/** @return array<array-key, mixed> the articles the tag is on, those in the bin included */
function articlesWithTheTag(Tag $tag): array
{
    return Taggable::query()->where('tag_id', $tag->getKey())->orderBy('taggable_id')->pluck('taggable_id')->all();
}

it('gives an article its tags back when it is restored from the bin', function (Closure $delete, Closure $restore): void {
    [$article, $neighbour] = $this->articles;

    $delete($article);

    expect($article->refresh()->trashed())->toBeTrue()
        ->and($this->tag->refresh()->taggables()->count())->toBe(2);

    $restore($article);

    expect($article->refresh()->trashed())->toBeFalse()
        ->and($article->tags->modelKeys())->toBe([$this->tag->getKey()])
        ->and($neighbour->refresh()->tags->modelKeys())->toBe([$this->tag->getKey()]);
})->with([
    'from its row in the list' => [
        fn (Article $article): mixed => livewire(ListArticles::class)->callTableAction('delete', $article),
        fn (Article $article): mixed => livewire(ListArticles::class)->filterTable('trashed', false)->callTableAction('restore', $article),
    ],
    'several at once' => [
        fn (Article $article): mixed => livewire(ListArticles::class)->callTableBulkAction('delete', [$article]),
        fn (Article $article): mixed => livewire(ListArticles::class)->filterTable('trashed', false)->callTableBulkAction('restore', [$article]),
    ],
    'from its edit screen' => [
        fn (Article $article): mixed => livewire(EditArticle::class, ['record' => $article->getRouteKey()])->callAction('delete'),
        fn (Article $article): mixed => $article->restore(),
    ],
]);

it('takes the tags off an article that is deleted for good', function (): void {
    [$article, $neighbour] = $this->articles;
    $article->delete();
    $told = [];
    Event::listen(PageDeleted::class, static function (PageDeleted $event) use (&$told): void {
        $told[] = [$event->page::class, $event->page->getKey(), $event->page->exists];
    });

    livewire(ListArticles::class)->filterTable('trashed', false)->callTableBulkAction('forceDelete', [$article])->assertHasNoErrors();

    expect(Article::withTrashed()->whereKey($article->getKey())->exists())->toBeFalse()
        ->and(articlesWithTheTag($this->tag))->toBe([$neighbour->getKey()])
        // Menus take the article out once they hear that it is gone.
        ->and($told)->toBe([[Article::class, $article->getKey(), false]]);
});

it('leaves an article that could not be deleted for good in the bin, and tells nobody that it is gone', function (): void {
    [$article, $neighbour] = $this->articles;
    $this->articles->each->delete();
    Article::forceDeleting(static fn (Article $deleting): bool => ! $deleting->is($article));
    $told = [];
    Event::listen(PageDeleted::class, static function (PageDeleted $event) use (&$told): void {
        $told[] = $event->page->getKey();
    });

    livewire(ListArticles::class)->filterTable('trashed', false)->callTableBulkAction('forceDelete', [$article, $neighbour]);

    expect(Article::withTrashed()->pluck('id')->all())->toBe([$article->getKey()])
        ->and(articlesWithTheTag($this->tag))->toBe([$article->getKey()])
        ->and($told)->toBe([$neighbour->getKey()]);
});

it('tells other packages that a restored article is back', function (): void {
    $article = $this->articles->first();
    $article->delete();

    $told = [];
    Event::listen(PageSaved::class, static function (PageSaved $event) use (&$told): void {
        $told[] = [$event->page::class, $event->page->getKey()];
    });

    livewire(ListArticles::class)->filterTable('trashed', false)->callTableAction('restore', $article);

    expect($told)->toBe([[Article::class, $article->getKey()]]);
});
