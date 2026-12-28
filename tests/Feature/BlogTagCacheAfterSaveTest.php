<?php

declare(strict_types=1);

use Capell\Blog\Enums\CacheEnum;
use Capell\Core\Models\Site;
use Capell\Tags\Models\Tag;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

it('moves the tag lists on once a tag is committed', function (): void {
    $site = Site::factory()->withTranslations()->createOne();
    $tag = Tag::factory()->createOne(['site_id' => $site->getKey()]);
    $version = static fn (): mixed => Cache::get(CacheEnum::siteTagsVersion((int) $site->getKey(), (int) $site->language_id));
    $before = $version();

    DB::transaction(static function () use ($tag, $version, $before): void {
        $tag->update(['name' => ['en' => 'Renamed']]);
        expect($version())->toBe($before);
    });

    expect($version())->not->toBe($before);
});
