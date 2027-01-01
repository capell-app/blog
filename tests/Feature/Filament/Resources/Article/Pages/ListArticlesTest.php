<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Extenders\ResourceHeaderActionExtender;
use Capell\Admin\Contracts\Pages\PageTableStatusResolver;
use Capell\Admin\Data\ImportEntryData;
use Capell\Admin\Data\Pages\PageTableStatusData;
use Capell\Admin\Settings\AdminSettings;
use Capell\Admin\Support\ImportEntryRegistry;
use Capell\Admin\Support\Pages\DefaultPageTableStatusResolver;
use Capell\Blog\Actions\QuickCreateArticleAction;
use Capell\Blog\Data\ArticleTranslationCoverageData;
use Capell\Blog\Filament\Resources\Articles\ArticleResource;
use Capell\Blog\Filament\Resources\Articles\Pages\ListArticles;
use Capell\Blog\Models\Article;
use Capell\Blog\Support\Creator\BlogCreator;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Contracts\Publishable;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Tables\Columns\Column;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

use function Pest\Livewire\livewire;

use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * The publish status column holds its badges as a list (a Blocked badge comes before the status
 * when the page has a Critical readiness finding); Core releases before that held the label alone.
 * The article must show exactly its status label, with no Blocked badge.
 */
function publicationStateShows(string $label): Closure
{
    return static fn (Column $column): bool => Arr::wrap($column->getState()) === [$label];
}

uses(CreatesAdminUser::class)
    ->group('page', 'article');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

test('can list articles', function (): void {
    Page::factory()->withTranslations()->count(5)->create();

    $pages = Article::factory()->withTranslations()->withTags()->count(5)->create();

    livewire(ListArticles::class)
        ->assertSuccessful()
        ->assertCountTableRecords(5)
        ->assertCanSeeTableRecords($pages);
});

test('lists an article of a site without a domain with its path and no link', function (): void {
    // Bug caught: with the address column on, the whole list ended in a server error.
    $article = Article::factory()->withTranslations()->createOne();
    $article->pageUrls()->update(['url' => '/spring-launch']);
    SiteDomain::query()->where('site_id', $article->site_id)->get()->each->forceDelete();

    livewire(ListArticles::class)
        ->toggleAllTableColumns()
        ->assertSuccessful()
        ->assertSee('/spring-launch')
        ->assertDontSeeHtml('/spring-launch" target="_blank"');
});

test('new article opens a short form with only the title and summary when there is one blueprint, and removes generic peers', function (): void {
    Site::factory()->withTranslations()->create();
    resolve(BlogCreator::class)->createArticleLayout(createWidgets: false);
    resolve(BlogCreator::class)->createArticlePageType();

    $component = livewire(ListArticles::class)
        ->assertActionHasLabel('create', __('capell-blog::generic.new_article'))
        ->assertSee(__('capell-blog::generic.empty_articles'))
        ->mountAction('create')
        ->assertFormFieldVisible('title')
        ->assertFormFieldVisible('summary')
        ->assertFormFieldHidden('blueprint_id');

    $instance = $component->instance();
    $this->assertInstanceOf(ListArticles::class, $instance);
    expect(collect($instance->getCachedHeaderActions())
        ->filter(fn (Action|ActionGroup $action): bool => $action instanceof Action)
        ->map->getName()->values()->all())->toBe(['create']);
})->group('blog-editorial-queue');

test('new article creates a draft with its search title, address and description filled, then opens the editor', function (): void {
    Site::factory()->hasSiteDomains()->withTranslations()->create();
    resolve(BlogCreator::class)->createArticleLayout(createWidgets: false);
    resolve(BlogCreator::class)->createArticlePageType();

    $summary = str_repeat('A careful look at how the spring release changes publishing for small teams. ', 3);

    $component = livewire(ListArticles::class)
        ->mountAction('create')
        ->fillForm(['title' => 'Spring Launch Notes', 'summary' => $summary])
        ->callMountedAction()
        ->assertHasNoErrors();

    $article = Article::query()->where('name', 'Spring Launch Notes')->sole();
    $translation = $article->translations()->sole();
    $meta = is_array($translation->meta) ? $translation->meta : [];
    $description = is_string($meta['description'] ?? null) ? $meta['description'] : '';
    $urls = $article->pageUrls()->pluck('url')->all();

    $component->assertRedirect(ArticleResource::getUrl('edit', ['record' => $article]));

    expect($article->isDraftSentinel())->toBeTrue();
    expect($translation->only('title'))->toBe(['title' => 'Spring Launch Notes']);
    expect($meta)->toMatchArray(['slug' => 'spring-launch-notes', 'title' => 'Spring Launch Notes', 'summary' => trim($summary)]);
    expect(mb_strlen($description))->toBeGreaterThan(0)->toBeLessThanOrEqual(QuickCreateArticleAction::DESCRIPTION_LENGTH + 1);
    expect($description)->toEndWith('…');
    expect($urls)->toContain('/spring-launch-notes');

    livewire(ListArticles::class)
        ->mountAction('create')
        ->fillForm(['title' => 'Spring Launch Notes'])
        ->callMountedAction()
        ->assertHasNoErrors();

    $second = Article::query()->whereKeyNot($article->getKey())->where('name', 'Spring Launch Notes')->sole()->translations()->sole();

    $secondMeta = is_array($second->meta) ? $second->meta : [];
    $secondSlug = is_string($secondMeta['slug'] ?? null) ? $secondMeta['slug'] : '';

    expect($secondSlug)->not->toBe('spring-launch-notes')->toStartWith('spring-launch-notes');
    expect($secondMeta)->not->toHaveKey('description');
})->group('blog-editorial-queue');

test('new article refuses a language the chosen site does not publish in', function (): void {
    $site = Site::factory()->withTranslations()->create();
    resolve(BlogCreator::class)->createArticleLayout(createWidgets: false);
    resolve(BlogCreator::class)->createArticlePageType();

    $foreign = Language::factory()->create();

    livewire(ListArticles::class)
        ->mountAction('create')
        ->fillForm(['title' => 'Wrong language', 'site_id' => $site->getKey(), 'language_id' => $foreign->getKey()])
        ->callMountedAction()
        ->assertHasErrors();

    // The action refuses it too, for any caller that skips the form.
    expect(fn (): Article => QuickCreateArticleAction::run('Wrong language', null, $site->getKey(), $foreign->getKey()))
        ->toThrow(ValidationException::class)
        ->and(Article::query()->where('name', 'Wrong language')->exists())->toBeFalse();
})->group('blog-editorial-queue');

test('new article is not offered to an editor without the create permission', function (): void {
    $site = Site::factory()->withTranslations()->create();
    resolve(BlogCreator::class)->createArticleLayout(createWidgets: false);
    resolve(BlogCreator::class)->createArticlePageType();
    actAsArticleSiteEditor($site, ['ViewAny:Article', 'View:Article']);

    livewire(ListArticles::class)
        ->assertSuccessful()
        ->assertActionHidden('create');
})->group('blog-editorial-queue');

test('new article refuses a site the editor cannot write to', function (): void {
    $own = Site::factory()->withTranslations()->create();
    $foreign = Site::factory()->withTranslations()->create();
    resolve(BlogCreator::class)->createArticleLayout(createWidgets: false);
    resolve(BlogCreator::class)->createArticlePageType();
    actAsArticleSiteEditor($own, ['ViewAny:Article', 'View:Article', 'Create:Article']);

    livewire(ListArticles::class)
        ->mountAction('create')
        ->fillForm(['title' => 'Foreign article', 'site_id' => $foreign->getKey(), 'language_id' => $foreign->language_id])
        ->callMountedAction();

    // The action refuses it too, for any caller that skips the form.
    expect(Article::query()->where('name', 'Foreign article')->exists())->toBeFalse()
        ->and(fn (): Article => QuickCreateArticleAction::run('Foreign article', null, $foreign->getKey(), $foreign->language_id))
        ->toThrow(AuthorizationException::class)
        ->and(Article::query()->where('name', 'Foreign article')->exists())->toBeFalse();
})->group('blog-editorial-queue');

test('new article numbers an address another page on the same site uses, but not one on another site', function (): void {
    $site = Site::factory()->hasSiteDomains()->withTranslations()->create();
    $other = Site::factory()->hasSiteDomains()->withTranslations()->create();
    resolve(BlogCreator::class)->createArticleLayout(createWidgets: false);
    resolve(BlogCreator::class)->createArticlePageType();
    PageUrl::query()->create(['site_id' => $site->getKey(), 'language_id' => $site->language_id, 'url' => '/launch-notes', 'pageable_type' => (new Page)->getMorphClass(), 'pageable_id' => Page::factory()->create(['site_id' => $site->getKey()])->getKey()]);
    $elsewhere = QuickCreateArticleAction::run('Spring diary', null, $other->getKey(), $other->language_id);

    $slug = static function (Article $article): string {
        $meta = $article->translations()->sole()->meta;

        return is_array($meta) && is_string($meta['slug'] ?? null) ? $meta['slug'] : '';
    };

    expect($slug(QuickCreateArticleAction::run('Launch notes', null, $site->getKey(), $site->language_id)))
        ->not->toBe('launch-notes')->toStartWith('launch-notes')
        ->and($slug(QuickCreateArticleAction::run('Spring diary', null, $site->getKey(), $site->language_id)))->toBe('spring-diary')
        ->and($slug($elsewhere))->toBe('spring-diary');
})->group('blog-editorial-queue');

test('new article uses the blueprint chosen in the form when there is more than one', function (): void {
    Site::factory()->withTranslations()->create();
    resolve(BlogCreator::class)->createArticleLayout(createWidgets: false);
    $default = resolve(BlogCreator::class)->createArticlePageType();
    $alternative = $default->replicate();
    $alternative->forceFill(['key' => 'article-interview', 'name' => 'Interview', 'default' => false])->save();

    livewire(ListArticles::class)
        ->mountAction('create')
        ->assertFormFieldVisible('blueprint_id')
        ->fillForm(['title' => 'An interview', 'blueprint_id' => $alternative->getKey()])
        ->callMountedAction()
        ->assertHasNoErrors();

    expect(Article::query()->where('name', 'An interview')->sole()->blueprint_id)->toBe($alternative->getKey());
})->group('blog-editorial-queue');

test('zero eligible blueprints disables creation without reviving disabled choices', function (): void {
    $type = resolve(BlogCreator::class)->createArticlePageType();
    $type->update(['status' => false]);

    livewire(ListArticles::class)->assertActionDisabled('create');

    expect($type->refresh()->status)->toBeFalse();
    expect(Blueprint::query()->pageType()->where('group', 'article')->enabled()->count())->toBe(0);
})->group('blog-editorial-queue');

test('the editorial queue leads with image, title, author, tags, state, languages and dates', function (): void {
    $article = Article::factory()->withTranslations()->create();

    $component = livewire(ListArticles::class)
        ->assertTableColumnStateSet('name', $article->translation->title, $article)
        ->assertTableColumnExists('publication_state')
        ->assertTableColumnExists('translation_coverage');

    $instance = $component->instance();
    $this->assertInstanceOf(ListArticles::class, $instance);
    $columns = $instance->getTable()->getColumns();
    expect(array_slice(array_keys($columns), 0, 9))->toBe(['image', 'name', 'author.name', 'tag_chips', 'publication_state', 'site.name', 'translation_coverage', 'visible_from', 'updated_at']);
    foreach (['id', 'layout.name', 'type.name', 'created_at'] as $name) {
        $component->assertTableColumnExists($name, fn (Column $column): bool => $column->isToggledHiddenByDefault());
    }
})->group('blog-editorial-queue');

test('the queue uses the publication contract for article states', function (string $state, string $from, ?string $until, string $label, ?string $moment): void {
    $this->travelTo(new CarbonImmutable('2026-09-07 12:00:00'));
    $article = Article::factory()->withTranslations()->create(['visible_from' => $from, 'visible_until' => $until]);

    livewire(ListArticles::class)->assertTableColumnExists('publication_state', publicationStateShows($state === 'scheduled' ? $label : __($label)), $article);
    expect($article->publishVisibilityState()->value)->toBe($state);

    // The wording and the length of the month belong to Core, and change with its release; the day and
    // time the badge's tooltip gives must be the article's own.
    if ($moment !== null) {
        livewire(ListArticles::class)->assertTableColumnExists(
            'publication_state',
            function (Column $column) use ($moment): bool {
                $tooltip = $column->getTooltip();

                return is_string($tooltip) && preg_match($moment, $tooltip) === 1;
            },
            $article,
        );
    }
})->with([
    ['draft', '2126-09-07 12:00:00', null, 'capell-admin::table.page_status_draft_short', null],
    ['scheduled', '2026-09-09 12:00:00', null, '2d', '/\b9 Sep(tember)? 2026, 12:00/'],
    ['published', '2026-09-06 12:00:00', null, 'capell-admin::table.page_status_published_short', null],
    ['expired', '2026-09-05 12:00:00', '2026-09-06 12:00:00', 'capell-admin::table.page_status_expired_short', '/\b6 Sep(tember)? 2026, 12:00/'],
])->group('blog-editorial-states');

test('translation gaps are separate from publication state and scoped to site languages', function (): void {
    $english = Language::factory()->create(['name' => 'English']);
    $french = Language::factory()->create(['name' => 'French']);
    $site = Site::factory()->recycle($english)->create();
    $site->translations()->create(['language_id' => $french->id, 'title' => 'Site']);
    $article = Article::factory()->recycle($site)->create();
    $article->translations()->create(['language_id' => $english->id, 'title' => 'Article', 'meta' => ['slug' => 'article']]);
    $article->load(['site.languages', 'translations']);

    expect(ArticleTranslationCoverageData::fromArticle($article)->missingLanguages)->toBe(['French']);
    expect(ArticleTranslationCoverageData::fromArticle($article, $english->id)->missingLanguages)->toBe([]);
    livewire(ListArticles::class)->assertSee('Incomplete translation: French')
        ->filterTable('filter', ['language_id' => (string) $english->id])
        ->assertDontSee('Incomplete translation: French')
        ->assertCanSeeTableRecords([$article]);
})->group('blog-editorial-states');

test('editorial row relationships remain eager loaded as the queue grows', function (): void {
    $article = Article::factory()->withTranslations()->create(['name' => 'Initial queue article']);
    livewire(ListArticles::class);
    DB::enableQueryLog();
    DB::flushQueryLog();
    livewire(ListArticles::class);
    $small = count(DB::getQueryLog());
    Article::factory()->recycle($article->site)->withTranslations()->count(4)->sequence(fn (Sequence $sequence): array => ['name' => 'Queue growth article ' . $sequence->index])->create();
    DB::flushQueryLog();

    livewire(ListArticles::class)->assertCountTableRecords(5);
    $large = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($large)->toBeLessThanOrEqual($small + 2);
})->group('blog-editorial-query');

test('the queue honours publication resolver query contributions', function (): void {
    $article = Article::factory()->withTranslations()->create();
    app()->instance(PageTableStatusResolver::class, new class extends DefaultPageTableStatusResolver
    {
        public function modifyQuery(Builder $query): Builder
        {
            return $query->addSelect($query->getModel()->qualifyColumn('*'))->selectRaw('1 as editorial_status_ready');
        }

        public function resolve(Model&Pageable&Publishable $page): PageTableStatusData
        {
            return new PageTableStatusData(
                label: 'Editorial review',
                shortLabel: $page->getAttribute('editorial_status_ready') === 1 ? 'Editorial review' : 'Missing query contribution',
                tooltip: null,
                color: 'gray',
                icon: null,
            );
        }
    });

    livewire(ListArticles::class)->assertTableColumnExists('publication_state', publicationStateShows('Editorial review'), $article);
})->group('blog-editorial-extensions');

test('import remains secondary and honours registry permissions alongside header extenders', function (): void {
    resolve(BlogCreator::class)->createArticlePageType();
    resolve(AdminSettings::class)->enable_import_export = true;
    foreach (['allowed' => true, 'denied' => false] as $key => $allowed) {
        resolve(ImportEntryRegistry::class)->register(new ImportEntryData(
            key: $key,
            labelKey: 'capell-admin::exchanger.import.action_label',
            descriptionKey: null,
            icon: 'heroicon-o-arrow-up-tray',
            sort: 1,
            pageClasses: [ListArticles::class],
            actionFactory: fn (): Action => Action::make($key)->url('/import-' . $key),
            authorize: fn (): bool => $allowed,
        ));
    }

    $extender = new class implements ResourceHeaderActionExtender
    {
        public function supports(string $pageClass): bool
        {
            return $pageClass === ListArticles::class;
        }

        public function actions(): array
        {
            return [Action::make('editorial-extension')->url('/editorial-extension')];
        }
    };
    app()->instance($extender::class, $extender);
    app()->tag([$extender::class], ResourceHeaderActionExtender::TAG);

    $component = livewire(ListArticles::class)->assertActionHasUrl('editorial-extension', '/editorial-extension');
    $instance = $component->instance();
    $this->assertInstanceOf(ListArticles::class, $instance);
    $header = $instance->getCachedHeaderActions();
    $this->assertInstanceOf(Action::class, $header[0]);
    $this->assertInstanceOf(ActionGroup::class, $header[1]);
    expect($header[0]->getName())->toBe('create');
    expect($header)->toHaveCount(2);
    expect($header[1]->getColor())->toBe('gray');
    expect(array_keys($header[1]->getFlatActions()))->toEqualCanonicalizing(['editorial-extension', 'allowed']);

    $emptyActions = $instance->getTable()->getEmptyStateActions();
    $this->assertInstanceOf(Action::class, $emptyActions[0]);
    $this->assertInstanceOf(ActionGroup::class, $emptyActions[1]);
    expect($emptyActions[0]->getName())->toBe('create');
    expect(array_keys($emptyActions[1]->getFlatActions()))->toBe(['allowed']);
})->group('blog-editorial-extensions');

test("site tab badges count each site's articles", function (): void {
    $first = Site::factory()->withTranslations()->create();
    $second = Site::factory()->withTranslations()->create();

    Article::factory()->site($first)->withTranslations()->count(3)->create();
    Article::factory()->site($second)->withTranslations()->count(2)->create();
    Page::factory()->recycle($first)->withTranslations()->count(4)->create();

    $page = livewire(ListArticles::class)->instance();
    assert($page instanceof ListArticles);
    $tabs = $page->getTabs();

    expect($tabs[$first->id]->getBadge())->toBe('3')
        ->and($tabs[$second->id]->getBadge())->toBe('2');
});

/**
 * Signs in an editor who holds only the given grants, on one site.
 *
 * @param  list<string>  $grants
 */
function actAsArticleSiteEditor(Site $site, array $grants): void
{
    $user = test()->createUser();
    assert($user instanceof User);
    config()->set('permission.teams', true);
    resolve(PermissionRegistrar::class)->teams = true;
    $role = Role::query()->firstOrCreate(['name' => 'article-quick-create-editor', 'guard_name' => 'web']);

    foreach ($grants as $name) {
        $role->givePermissionTo(Permission::findOrCreate($name, 'web'));
    }

    $user->assignRoleForSite($site, $role);
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($site);
    test()->actingAs($user);
}

test('says why the list is empty when the account has no site assigned', function (): void {
    // Catches: an editor with no site being offered "New article" and told there are no articles yet.
    Site::factory()->withTranslations()->create();
    Permission::findOrCreate('ViewAny:Article', 'web');
    Permission::findOrCreate('View:Article', 'web');

    $this->actingAs($this->createUserWithPermission(['ViewAny:Article', 'View:Article']));

    livewire(ListArticles::class)
        ->assertSee(__('capell-blog::generic.empty_articles_no_site'))
        ->assertDontSee(__('capell-blog::generic.empty_articles'));
});

test('a deleted article is restored from its own row', function (): void {
    $live = Article::factory()->withTranslations()->create();
    $deleted = Article::factory()->withTranslations()->create();
    $deleted->delete();

    livewire(ListArticles::class)
        ->assertTableActionHidden('restore', $live)
        ->filterTable('trashed', false)
        ->assertTableActionVisible('restore', $deleted)
        ->callTableAction('restore', $deleted);

    expect($deleted->refresh()->trashed())->toBeFalse();
});

it('shows a stored article address as typed in the list', function (): void {
    $site = Site::factory()->hasSiteDomains()->withTranslations()->create();
    $article = Article::factory()->for($site)->withTranslations()->create(['name' => 'Spring notes']);

    // An address stored before the address field had its present rule.
    PageUrl::query()->where('pageable_id', $article->getKey())
        ->where('pageable_type', $article->getMorphClass())
        ->delete();
    PageUrl::query()->create([
        'site_id' => $site->getKey(),
        'language_id' => $site->language_id,
        'url' => "/spring'><b>notes</b>",
        'pageable_type' => $article->getMorphClass(),
        'pageable_id' => $article->getKey(),
    ]);

    livewire(ListArticles::class)
        ->toggleAllTableColumns()
        ->assertSuccessful()
        ->assertSee("/spring'><b>notes</b>")
        ->assertDontSeeHtml('<b>notes</b>');
});
