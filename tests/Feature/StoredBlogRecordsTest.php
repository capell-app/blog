<?php

declare(strict_types=1);

use Capell\Blog\Enums\CacheEnum;
use Capell\Blog\Models\Article;
use Capell\Blog\Support\Creator\BlogCreator;
use Capell\Blog\Support\Loader\BlogLoader;
use Capell\Blog\Support\Loader\TagLoader;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Site;
use Capell\Core\Support\Cache\CapellCacheManager;
use Capell\Tags\Data\ResolvedTagSlugData;
use Capell\Tags\Enums\TagTypeEnum;
use Capell\Tags\Models\Tag;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

// Laravel's own setting for a new application: the cache gives back no objects.
beforeEach(function (): void {
    $this->folder = storage_path('framework/testing/stored-blog-' . getmypid());
    config([
        'cache.default' => 'file',
        'cache.stores.file' => ['driver' => 'file', 'path' => $this->folder],
        'cache.serializable_classes' => false,
        'capell.disable_cache' => false,
    ]);
    Cache::forgetDriver('file');
    $this->nextRequest = static function (): void {
        resolve(CapellCacheManager::class)->flushLocalCache();
        DB::enableQueryLog();
        DB::flushQueryLog();
    };
    $this->site = Site::factory()->withTranslations()->createOne();
    $this->language = $this->site->language;
});

afterEach(function (): void {
    File::deleteDirectory($this->folder);
    Cache::forgetDriver('file');
});

it('counts the months of the archive once for every visitor', function (): void {
    $type = resolve(BlogCreator::class)->createArticlePageType();
    Article::factory()->site($this->site)->type($type)->withTranslations($this->site->languages)
        ->create(['visible_from' => CarbonImmutable::parse('2026-01-15 10:00:00')]);
    $months = function () use ($type): array {
        $archives = BlogLoader::getArchives($this->site, $this->language, (string) $type->group, pagination: false);

        return $archives instanceof Collection ? $archives->all() : $archives->items();
    };

    ($this->nextRequest)();
    $first = $months();
    ($this->nextRequest)();
    $second = $months();

    expect($first)->toHaveCount(1)
        ->and($second)->toEqual($first)
        ->and(array_filter(array_column(DB::getQueryLog(), 'query'), static fn (string $sql): bool => str_contains($sql, 'visible_from')))->toBe([]);
});

it('answers for a tag address from what is stored, or finds the tag again when that is of no use', function (): void {
    $tag = Tag::factory()->createOne(['site_id' => $this->site->getKey(), 'type' => TagTypeEnum::Page->value]);
    $slug = (string) $tag->getTranslation('slug', $this->language->code);
    $find = fn (): ?ResolvedTagSlugData => TagLoader::tagPageResolution($slug, $this->site, $this->language);

    foreach (range(1, 2) as $request) {
        ($this->nextRequest)();
        expect($find()?->tag->is($tag))->toBeTrue()->and($find()?->canonicalSlug)->toBe($slug);
    }

    CapellCore::setToCache(CacheEnum::tagPage($this->site->id, $this->language->id, $slug), ['tag' => null, 'requested' => $slug, 'canonical' => $slug]);
    ($this->nextRequest)();

    expect($find()?->tag->is($tag))->toBeTrue()
        ->and(TagLoader::tagPageResolution('no-such-tag', $this->site, $this->language))->toBeNull();
});
