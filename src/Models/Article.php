<?php

declare(strict_types=1);

namespace Capell\Blog\Models;

use ArrayAccess;
use Bkwld\Cloner\Cloneable;
use Capell\Blog\Actions\ClearArticleTagChangeCacheAction;
use Capell\Blog\Actions\ClearBlogContentCacheAction;
use Capell\Blog\Bridges\PublishingStudio\BelongsToOptionalWorkspace;
use Capell\Blog\Database\Factories\ArticleFactory;
use Capell\Blog\Enums\BlogPageTypeEnum;
use Capell\Blog\Observers\ArticleObserver;
use Capell\Blog\Policies\ArticlePolicy;
use Capell\Blog\Support\History\ArticleStateSerializer;
use Capell\Blog\Support\Loader\BlogLoader;
use Capell\Core\Concerns\HasCapellMedia;
use Capell\Core\Concerns\HasCapellTable;
use Capell\Core\Contracts\DraftableContract;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Contracts\Publishing\SchedulesPublication;
use Capell\Core\Data\Database\SqlFragment;
use Capell\Core\Enums\BlueprintGroupEnum;
use Capell\Core\Enums\BlueprintSubjectEnum;
use Capell\Core\Enums\ContentStructure;
use Capell\Core\Enums\MediaCollectionEnum;
use Capell\Core\Enums\PageOrderEnum;
use Capell\Core\EventSourcing\Aggregates\PageAggregate;
use Capell\Core\EventSourcing\Concerns\IsEventSourced;
use Capell\Core\EventSourcing\Contracts\EventSourced;
use Capell\Core\EventSourcing\Contracts\EventSourcedStateSerializer;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Concerns\CloneableExcept;
use Capell\Core\Models\Concerns\HasAssets;
use Capell\Core\Models\Concerns\HasBlueprint;
use Capell\Core\Models\Concerns\HasBlueprints;
use Capell\Core\Models\Concerns\HasMetaData;
use Capell\Core\Models\Concerns\HasMorphModelRelations;
use Capell\Core\Models\Concerns\HasPageOrdering;
use Capell\Core\Models\Concerns\HasPublishDates;
use Capell\Core\Models\Concerns\HasTranslations;
use Capell\Core\Models\Concerns\HasUserstamps;
use Capell\Core\Models\Contracts\Blueprintable;
use Capell\Core\Models\Contracts\Publishable;
use Capell\Core\Models\Contracts\Translatable;
use Capell\Core\Models\Contracts\Userstampable;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\PageRevision;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Activity\ActivityLogCompat;
use Capell\Core\Support\Activity\LogOptions;
use Capell\Core\Support\Activity\LogsActivity;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\Tags\Models\Concerns\HasTags;
use Capell\Tags\Models\Tag;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use LogicException;
use Override;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Staudenmeir\EloquentJsonRelations\HasJsonRelationships;

/**
 * @method HasOne<Translation, $this>|MorphOne<Translation, $this> translation()
 */
#[ObservedBy(ArticleObserver::class)]
#[UsePolicy(ArticlePolicy::class)]
class Article extends Model implements Blueprintable, DraftableContract, EventSourced, HasMedia, Pageable, Publishable, SchedulesPublication, Translatable, Userstampable
{
    use BelongsToOptionalWorkspace;
    use Cloneable;
    use CloneableExcept;
    use HasAssets;
    use HasBlueprint;
    use HasBlueprints;
    use HasCapellMedia;
    use HasCapellTable;

    /** @use HasFactory<ArticleFactory> */
    use HasFactory;

    use HasJsonRelationships;
    use HasMetaData;
    use HasMorphModelRelations;

    /** @use HasPageOrdering<self> */
    use HasPageOrdering;

    use HasPublishDates;
    use HasTags;
    use HasTranslations;
    use HasUserstamps;
    use IsEventSourced;
    use LogsActivity;
    use SoftDeletes;

    protected $table = 'articles';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'layout_id',
        'meta',
        'name',
        'order',
        'uuid',
        'visible_from',
        'visible_until',
        'site_id',
        'blueprint_id',
        'author_id',
    ];

    /**
     * @var array<array-key, mixed>
     */
    protected array $clone_exempt_attributes = [
        'hidden',
        'uuid',
        // A duplicate is a new draft: it never inherits the original's publish or end date.
        'visible_from',
        'visible_until',
    ];

    protected static string $factory = ArticleFactory::class;

    #[Override]
    public static function getDefaultType(?string $group): ?Blueprint
    {
        return Blueprint::query()
            ->where('type', BlueprintSubjectEnum::Page)
            ->when(
                $group !== null,
                fn (Builder $query): Builder => in_array($group, ['page', 'default'], true)
                    ? $query->where(
                        fn (Builder $query): Builder => $query
                            ->whereNull('group')
                            ->orWhereIn('group', [
                                BlueprintGroupEnum::Default->value,
                                BlueprintGroupEnum::System->value,
                            ]),
                    )
                    : $query->where('group', $group),
            )
            ->where('key', BlogPageTypeEnum::Article->value)
            ->orderBy('order')
            ->orderBy('default', 'desc')
            ->orderBy('name')
            ->first();
    }

    #[Override]
    public static function hasPageHierarchy(): bool
    {
        return false;
    }

    #[Override]
    public static function defaultOrdering(): PageOrderEnum
    {
        return PageOrderEnum::Latest;
    }

    #[Override]
    public function shouldLogVisit(): bool
    {
        return ! (bool) ($this->blueprint?->meta['disable_visit_logs'] ?? false);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return ActivityLogCompat::options('article', [
            'updated_at',
            'created_at',
            'deleted_at',
            'workspace_id',
            'shadowed_by_workspace_id',
            'created_by',
            'author_id',
            'updated_by',
            'deleted_by',
        ]);
    }

    #[Override]
    public function registerMediaCollections(): void
    {
        $this->addMediaCollection(MediaCollectionEnum::Image->value)->singleFile();
    }

    #[Override]
    public function getParentUrl(Language $language, bool $fullUrl = false): string
    {
        $site = $this->site;

        throw_unless($site instanceof Site, LogicException::class, 'Article requires a site to build its parent URL.');

        $url = $fullUrl ? $site->getSiteDomainUrl($language) : '/';

        $blogUrl = BlogLoader::getBlogPageUrl(site: $site, language: $language, fullUrl: $fullUrl);

        // The path already starts with a slash, and two of them make a link to another host.
        return $url . ($fullUrl ? $blogUrl : ltrim($blogUrl, '/'));
    }

    public function getPublishDate(): ?CarbonImmutable
    {
        $date = $this->visible_from ?? $this->created_at;

        return $date !== null ? CarbonImmutable::make($date) : null;
    }

    /** @return list<string> */
    #[Override]
    public function scheduledPublicationSurrogateKeys(): array
    {
        // The shared sweep calls this before dispatching HTML invalidation.
        // A synchronous purge must not let requests rebuild HTML from stale Blog data.
        ClearBlogContentCacheAction::run($this);

        return [
            sprintf('page-%d', $this->id),
            sprintf('site-%d', $this->site_id),
        ];
    }

    #[Override]
    public function getDraftKey(): string
    {
        $key = $this->getKey();

        throw_unless(is_int($key) || is_string($key), LogicException::class, 'Article requires a persisted key for draft operations.');

        return (string) $key;
    }

    /**
     * The person shown as the article's author, which may differ from the record creator.
     *
     * @return BelongsTo<Model, $this>
     */
    public function author(): BelongsTo
    {
        /** @var class-string<Model> $userClass */
        $userClass = $this->getUserClass();

        return $this->belongsTo($userClass, 'author_id');
    }

    /**
     * @return BelongsTo<Layout, $this>
     */
    public function layout(): BelongsTo
    {
        return $this->belongsTo(Layout::class);
    }

    /** @return HasOne<Translation, $this>|MorphOne<Translation, $this> */
    #[Override]
    public function translation(): HasOne|MorphOne
    {
        $relation = $this->morphOne(Translation::class, 'translatable');

        if (method_exists($relation, 'chaperone')) {
            $relation->chaperone('translatable');
        }

        return $relation;
    }

    /** @return BelongsTo<Site, Model> */
    #[Override]
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /** @return MorphOne<PageUrl, Model> */
    #[Override]
    public function pageUrl(): MorphOne
    {
        /** @var MorphOne<PageUrl, Model> $relation */
        $relation = $this->morphOne(PageUrl::class, 'pageable');

        return $relation;
    }

    /** @return MorphMany<PageUrl, Model> */
    #[Override]
    public function pageUrls(): MorphMany
    {
        $model = $this->morphMany(PageUrl::class, 'pageable');

        if (method_exists($model, 'chaperone')) {
            $model->chaperone('pageable');
        }

        return $model;
    }

    /** @return MorphMany<Article, $this> */
    #[Override]
    public function canonicalPages(): MorphMany
    {
        return $this->morphMany(
            self::class,
            'canonical_pageable',
            'meta->canonical_pageable_type',
            'meta->canonical_pageable_id',
        );
    }

    /** @return MorphOne<Media, $this> */
    public function image(): MorphOne
    {
        return $this->morphOneMedia(MediaCollectionEnum::Image->value);
    }

    /**
     * @param  array<array-key, mixed>|ArrayAccess<array-key, mixed>|string  $tags
     */
    public function syncTags(string|array|ArrayAccess $tags): static
    {
        if (is_string($tags)) {
            $tags = Arr::wrap($tags);
        }

        // A tag created here belongs to the article's site, as the Tags package's own sync does.
        /** @var class-string<Tag> $className */
        $className = static::getTagClassName();
        /** @var array<int|string, string|Tag>|ArrayAccess<int|string, string|Tag> $tags */
        $foundTags = $className::findOrCreateForSite($tags, siteId: $this->tagSiteId());
        $tagRecords = $foundTags instanceof Collection
            ? $foundTags
            : new Collection([$foundTags]);

        $changes = $this->tags()->sync($tagRecords->pluck('id')->toArray());

        if ($changes['attached'] !== [] || $changes['detached'] !== []) {
            $this->clearTagChangeCache();
        }

        return $this;
    }

    /**
     * @param  array<array-key, mixed>|ArrayAccess<array-key, mixed>  $tags
     */
    public function syncTagsWithType(array|ArrayAccess $tags, ?string $type = null): static
    {
        // This replaces the Tags package's sync to clear the Blog caches, so it keeps that sync's site: a tag created
        // from the article form belongs to the article's site, and a tag the site already has is reused.
        /** @var class-string<Tag> $className */
        $className = static::getTagClassName();
        $siteId = $this->tagSiteId();
        /** @var array<int|string, string|Tag>|ArrayAccess<int|string, string|Tag> $tags */
        if ($this->languages->isNotEmpty()) {
            $tagRecords = new Collection;

            $this->languages->each(function (Language $language) use (&$tagRecords, &$tags, $className, $type, $siteId): void {
                $tagRecords->push($className::findOrCreateForSite($tags, $type, $language->code, $siteId));
            });

            $tags = $tagRecords->flatten();
        } else {
            $foundTags = $className::findOrCreateForSite($tags, $type, siteId: $siteId);
            $tags = $foundTags instanceof Collection
                ? $foundTags
                : new Collection([$foundTags]);
        }

        // The article form saves its tag field on every save, so the site's stored pages are cleared only when
        // the tags really changed.
        $before = $this->currentTagIds();
        $this->syncTagIds($tags->pluck('id')->toArray(), $type);

        if ($this->currentTagIds() !== $before) {
            $this->clearTagChangeCache();
        }

        return $this;
    }

    #[Override]
    public function canonicalPage(): MorphTo
    {
        return $this->morphTo(type: 'meta->canonical_pageable_type', id: 'meta->canonical_pageable_id');
    }

    /**
     * @return HasMany<self, $this>
     */
    public function draftRevisions(): HasMany
    {
        return $this->hasMany(self::class, 'id', 'id')->whereRaw('0=1');
    }

    /** @return class-string<PageAggregate> */
    #[Override]
    public function eventSourcedAggregate(): string
    {
        return PageAggregate::class;
    }

    #[Override]
    public function eventSourcedSerializer(): EventSourcedStateSerializer
    {
        return resolve(ArticleStateSerializer::class);
    }

    /**
     * The article's earlier versions, shown under History in the editor.
     *
     * @return HasMany<PageRevision, $this>
     */
    public function pageRevisions(): HasMany
    {
        return $this->hasMany(PageRevision::class, 'page_uuid', 'uuid')
            ->orderByDesc('version');
    }

    /** A copy is saved before its caller can date it, and no publish date means live now, so it starts as a draft. */
    public function onCloning(self $source, mixed $child = null, mixed $attributes = null): void
    {
        $this->visible_from = PublishSentinel::draftValue();
    }

    /** @return Builder<self> */
    public function nextSiblings(): Builder
    {
        $effectivePublishDateExpression = $this->effectivePublishDateExpression();
        $currentPublishDate = $this->visible_from ?? $this->created_at;

        $query = self::query()
            ->whereKeyNot($this->getKey())
            ->where('site_id', $this->site_id)
            ->where(function (Builder $query) use ($effectivePublishDateExpression, $currentPublishDate): void {
                new SqlFragment(
                    $effectivePublishDateExpression->sql . ' > ?',
                    [...$effectivePublishDateExpression->bindings, $currentPublishDate],
                )->applyWhere($query->getQuery());

                $query->orWhere(function (Builder $query) use ($effectivePublishDateExpression, $currentPublishDate): void {
                    new SqlFragment(
                        $effectivePublishDateExpression->sql . ' = ?',
                        [...$effectivePublishDateExpression->bindings, $currentPublishDate],
                    )->applyWhere($query->getQuery());

                    $query->where('id', '>', $this->getKey());
                });
            });

        $order = new SqlFragment(
            $effectivePublishDateExpression->sql,
            $effectivePublishDateExpression->bindings,
        );
        $query->getQuery()->orderBy($order->expression());
        $query->getQuery()->addBinding($order->bindings, 'order');

        return $query->orderBy('id');
    }

    /** @return Builder<self> */
    public function prevSiblings(): Builder
    {
        $effectivePublishDateExpression = $this->effectivePublishDateExpression();
        $currentPublishDate = $this->visible_from ?? $this->created_at;

        $query = self::query()
            ->whereKeyNot($this->getKey())
            ->where('site_id', $this->site_id)
            ->where(function (Builder $query) use ($effectivePublishDateExpression, $currentPublishDate): void {
                new SqlFragment(
                    $effectivePublishDateExpression->sql . ' < ?',
                    [...$effectivePublishDateExpression->bindings, $currentPublishDate],
                )->applyWhere($query->getQuery());

                $query->orWhere(function (Builder $query) use ($effectivePublishDateExpression, $currentPublishDate): void {
                    new SqlFragment(
                        $effectivePublishDateExpression->sql . ' = ?',
                        [...$effectivePublishDateExpression->bindings, $currentPublishDate],
                    )->applyWhere($query->getQuery());

                    $query->where('id', '<', $this->getKey());
                });
            });

        $order = new SqlFragment(
            $effectivePublishDateExpression->sql,
            $effectivePublishDateExpression->bindings,
        );
        $query->getQuery()->orderBy($order->expression(), 'desc');
        $query->getQuery()->addBinding($order->bindings, 'order');

        return $query->orderBy('id', 'desc');
    }

    #[Override]
    protected static function booted(): void
    {
        static::creating(function (self $article): void {
            if ($article->uuid === null || $article->uuid === '') {
                $article->uuid = Str::uuid()->toString();
            }
        });
    }

    /**
     * Mirror Page's content_structure accessor so shared admin page forms
     * (inherited via EditPage) can read the active authoring mode off an
     * Article record. Articles have no per-record override, so this resolves
     * to the Blueprint default.
     */
    protected function getContentStructureAttribute(): ?ContentStructure
    {
        return $this->blueprint?->content_structure;
    }

    /** @return array<array-key, mixed>|null */
    protected function getUrlParamsAttribute(): ?array
    {
        $meta = $this->blueprint?->getAttribute('meta');

        if (! is_array($meta)) {
            return null;
        }

        return is_array($meta['url_params'] ?? null) ? $meta['url_params'] : null;
    }

    #[Override]
    protected function casts(): array
    {
        return [
            'meta' => 'json',
            'visible_from' => 'datetime',
            'visible_until' => 'datetime',
        ];
    }

    private function effectivePublishDateExpression(): SqlFragment
    {
        return SqlFragment::raw(
            sprintf('COALESCE(%s, %s)', $this->qualifyColumn('visible_from'), $this->qualifyColumn('created_at')),
        );
    }

    /** @return list<int> */
    private function currentTagIds(): array
    {
        $ids = $this->tags()->allRelatedIds()->map(intval(...))->all();
        sort($ids);

        return $ids;
    }

    private function clearTagChangeCache(): void
    {
        if ($this->exists) {
            ClearArticleTagChangeCacheAction::run([$this]);
        }
    }
}
