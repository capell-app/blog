<?php

declare(strict_types=1);

use Capell\Blog\Enums\BlogPageTypeEnum;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Illuminate\Console\Command;

it('creates the blog, archives and tags pages for the chosen site only', function (): void {
    $site = Site::factory()->withTranslations()->create();
    $other = Site::factory()->withTranslations()->create();

    $this->artisan('capell:blog-create-pages', ['site' => $site->id])
        ->assertExitCode(Command::SUCCESS);

    $types = static fn (Site $site): array => Page::query()
        ->where('site_id', $site->getKey())
        ->with('blueprint')
        ->get()
        ->pluck('blueprint.key')
        ->all();

    expect($types($site))->toContain(BlogPageTypeEnum::Blog->value, BlogPageTypeEnum::Archive->value, BlogPageTypeEnum::Tag->value)
        ->and($types($other))->toBe([]);
});
