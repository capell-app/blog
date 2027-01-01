<?php

declare(strict_types=1);

use Capell\Blog\Actions\CalculateArticleReadingTimeAction;
use Capell\Blog\Actions\DuplicateArticleAction;
use Capell\Blog\Filament\Actions\DuplicateArticleHeaderAction;
use Capell\Blog\Filament\Resources\Articles\Pages\EditArticle;
use Capell\Blog\Filament\Resources\Articles\Pages\ListArticles;
use Capell\Blog\Models\Article;
use Capell\Core\Models\Translation;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;

use function Pest\Livewire\livewire;

use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class)->group('page', 'article');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

/**
 * Signs in an editor who holds the given grants (on top of viewing and updating) on the article's site only.
 *
 * @param  list<string>  $grants
 */
function actAsSiteEditor(Article $article, array $grants): Role
{
    $user = test()->createUser();
    assert($user instanceof User);
    config()->set('permission.teams', true);
    resolve(PermissionRegistrar::class)->teams = true;
    $role = Role::query()->firstOrCreate(['name' => 'article-editor', 'guard_name' => 'web']);
    foreach (['ViewAny:Article', 'View:Article', 'Update:Article', ...$grants] as $name) {
        $role->givePermissionTo(Permission::findOrCreate($name, 'web'));
    }

    $user->assignRoleForSite($article->site()->firstOrFail(), $role);
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($article->site_id);
    test()->actingAs($user);

    return $role;
}

/** An article whose first translation holds the given number of words of body text. */
function articleWithWords(int $words): Article
{
    $article = Article::factory()->withTranslations()->create();
    setArticleBody($article, $words === 0 ? '' : '<p>' . implode(' ', array_fill(0, $words, 'word')) . '</p>');

    return $article->refresh();
}

function setArticleBody(Article $article, mixed $content): void
{
    $translation = $article->translation()->firstOrFail();
    $translation->content = $content;
    $translation->save();
}

test('reading time counts the body text at 220 words a minute, rounded up', function (int $words, int $minutes): void {
    $article = articleWithWords($words);

    expect(CalculateArticleReadingTimeAction::run($article))->toBe(['words' => $words, 'minutes' => $minutes]);
})->with([
    'no text' => [0, 0],
    'one word' => [1, 1],
    'exactly two minutes' => [440, 2],
    'one word over' => [441, 3],
]);

test('reading time ignores markup and counts only content blocks', function (): void {
    $article = Article::factory()->withTranslations()->create();
    setArticleBody($article, [
        ['type' => 'content', 'data' => ['content' => '<p>Three <strong>real</strong> words&nbsp;here</p>']],
        ['type' => 'image', 'data' => ['content' => 'not counted at all']],
    ]);

    expect(CalculateArticleReadingTimeAction::run($article->refresh())['words'])->toBe(4);
});

test('saving the body stores the word count and reading time on the article', function (): void {
    $article = articleWithWords(0);
    expect($article->meta['word_count'] ?? null)->toBe(0);

    setArticleBody($article, '<p>' . implode(' ', array_fill(0, 500, 'word')) . '</p>');

    expect($article->refresh()->meta)->toMatchArray(['word_count' => 500, 'reading_minutes' => 3]);
});

test('the editor sidebar shows the length of the article', function (): void {
    $article = articleWithWords(500);

    livewire(EditArticle::class, ['record' => $article->getRouteKey()])
        ->assertSuccessful()
        ->assertSee('Length')
        ->assertSee('500 words · 3 min read');

    $empty = articleWithWords(0);
    livewire(EditArticle::class, ['record' => $empty->getRouteKey()])->assertSee('No text yet');
});

test('the length is right after one save, on the screen and in the stored article', function (): void {
    $article = articleWithWords(500);
    $editor = livewire(EditArticle::class, ['record' => $article->getRouteKey()]);
    $key = array_key_first($editor->get('data.translations'));

    // Another setting saved with the text used to write the old length back over the new one.
    $editor->set("data.translations.{$key}.content", '<p>Just four words here</p>')
        ->set('data.meta.canonical_note', 'x')
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertSee('4 words · 1 min read');

    expect($article->refresh()->meta)->toMatchArray(['word_count' => 4, 'reading_minutes' => 1]);
});

test('a duplicate is a new draft: no publish or end date, a new name and slug', function (): void {
    $article = articleWithWords(10);
    $article->forceFill(['visible_from' => now()->subDay(), 'visible_until' => now()->addMonth()])->save();

    $replica = DuplicateArticleAction::run($article->refresh());

    expect($replica->getKey())->not->toBe($article->getKey())
        ->and($replica->isDraftSentinel())->toBeTrue()
        ->and($replica->visible_until)->toBeNull()
        ->and($replica->name)->not->toBe($article->name)
        ->and($replica->translation()->first()?->slug)->not->toBeNull()->not->toBe($article->translation()->first()?->slug)
        ->and($replica->meta)->toMatchArray(['word_count' => 10, 'reading_minutes' => 1]);
    expect($article->refresh()->visible_from)->not->toBeNull();
});

test('Copy on the editor creates the copy and opens it', function (): void {
    $article = articleWithWords(10);

    livewire(EditArticle::class, ['record' => $article->getRouteKey()])
        ->callAction(DuplicateArticleHeaderAction::class)
        ->assertHasNoActionErrors()
        ->assertRedirect();

    expect(Article::query()->count())->toBe(2);
});

test('the articles list duplicates a row as a draft', function (): void {
    $article = articleWithWords(10);

    livewire(ListArticles::class)
        ->callTableAction(DuplicateArticleHeaderAction::class, $article)
        ->assertHasNoTableActionErrors();

    expect(Article::query()->count())->toBe(2);
});

test('a duplicate is a draft that the public article queries do not return', function (): void {
    $article = articleWithWords(10);
    $article->forceFill(['visible_from' => now()->subDay(), 'visible_until' => null])->save();
    expect(Article::query()->published()->whereKey($article->getKey())->exists())->toBeTrue();

    $replica = DuplicateArticleAction::run($article->refresh());

    expect(Article::query()->published()->whereKey($replica->getKey())->exists())->toBeFalse()
        ->and(Article::query()->draft()->whereKey($replica->getKey())->exists())->toBeTrue();
});

test('a duplicate carries every translation of the original', function (): void {
    $article = articleWithWords(10);

    $replica = DuplicateArticleAction::run($article->refresh());

    expect($replica->translations)->toHaveCount($article->translations()->count())
        ->and($replica->translation()->first()?->content)->toEqual($article->translation()->first()?->content);
});

test('duplicating again keeps the slug unique in each language', function (): void {
    $article = articleWithWords(10);

    $first = DuplicateArticleAction::run($article->refresh());
    $second = DuplicateArticleAction::run($article->refresh());

    $slugs = Translation::query()
        ->where('translatable_type', $article->getMorphClass())
        ->get()
        ->map(fn (Translation $translation): string => $translation->language_id . ':' . $translation->slug);

    expect($first->getKey())->not->toBe($second->getKey())
        ->and($slugs->count())->toBeGreaterThanOrEqual(3)
        ->and($slugs->unique()->count())->toBe($slugs->count());
});

test('a copy is called Copy and is numbered in its name and its address, as a copied page is', function (string $locale, string $label): void {
    $article = articleWithWords(10);
    $article->update(['name' => 'Fresh fish']);
    $article->translation()->firstOrFail()->update(['meta' => ['slug' => 'fresh-fish']]);
    app()->setLocale($locale);

    $first = DuplicateArticleAction::run($article->refresh());
    $second = DuplicateArticleAction::run($first);

    expect(DuplicateArticleHeaderAction::make()->getLabel())->toBe($label)
        ->and([$first->name, $first->translation()->firstOrFail()->slug])->toBe(['Fresh fish (2)', 'fresh-fish-2'])
        ->and([$second->name, $second->translation()->firstOrFail()->slug])->toBe(['Fresh fish (3)', 'fresh-fish-3'])
        ->and(mb_strlen((string) __('capell-blog::article.duplicate.description')))->toBeLessThanOrEqual(120);
})->with([['en', 'Copy'], ['de', 'Kopieren']]);

test('duplicating needs both the replicate and the create permission', function (array $grants, bool $allowed): void {
    /** @var list<string> $grants */
    $article = articleWithWords(10);
    actAsSiteEditor($article, $grants);

    $editor = livewire(EditArticle::class, ['record' => $article->getRouteKey()]);
    $list = livewire(ListArticles::class);

    if ($allowed) {
        $editor->assertActionVisible(DuplicateArticleHeaderAction::class);
        $list->assertTableActionVisible(DuplicateArticleHeaderAction::class, $article);
    } else {
        $editor->assertActionHidden(DuplicateArticleHeaderAction::class);
        $list->assertTableActionHidden(DuplicateArticleHeaderAction::class, $article);

        // A hand-made request cannot run it either.
        $editor->call('mountAction', 'duplicateArticle')->call('callMountedAction');
        expect(Article::query()->count())->toBe(1);
    }
})->with([
    'replicate only' => [['Replicate:Article'], false],
    'create only' => [['Create:Article'], false],
    'neither' => [[], false],
    'both' => [['Replicate:Article', 'Create:Article'], true],
]);

test('a duplicate mounted before the create permission was revoked does not run', function (): void {
    $article = articleWithWords(10);
    $role = actAsSiteEditor($article, ['Replicate:Article', 'Create:Article']);

    $editor = livewire(EditArticle::class, ['record' => $article->getRouteKey()])
        ->mountAction(DuplicateArticleHeaderAction::class);

    $role->revokePermissionTo('Create:Article');
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    $editor->callMountedAction();

    expect(Article::query()->count())->toBe(1);
});
