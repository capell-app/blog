<?php

declare(strict_types=1);

namespace Capell\Blog\Listeners;

use Capell\Blog\Enums\BlogPageTypeEnum;
use Capell\Blog\Models\Article;
use Capell\Core\Actions\SetupPageUrlsAction;
use Capell\Core\Events\PageUrlsRewritten;
use Capell\Core\Exceptions\PageUrlCollisionException;
use Capell\Core\Models\Page;
use Capell\Core\Support\Cache\CapellCacheManager;

/**
 * An article's address starts with the blog page's, and it is no page under it. So when the blog page moves,
 * alone or with a page above it, its articles are moved here and their old addresses forward like a page's.
 */
final class MoveArticlesWithBlogPage
{
    public function handle(PageUrlsRewritten $event): void
    {
        if (! $event->page instanceof Page) {
            return;
        }

        $moved = array_keys($event->descendantUrlChanges);

        if ($event->urlChanges !== []) {
            $moved[] = $event->page->id;
        }

        $sites = Page::query()
            ->whereKey($moved)
            ->whereRelation('blueprint', 'key', BlogPageTypeEnum::Blog->value)
            ->pluck('site_id');

        if ($sites->isEmpty()) {
            return;
        }

        // The save that moved the blog is not over, so the cache may still hold the blog at its old address.
        resolve(CapellCacheManager::class)->withoutStoredCopies(
            fn (): bool => Article::query()
                ->whereIn('site_id', $sites)
                ->with('site')
                ->chunkById(100, function ($articles) use ($event): void {
                    foreach ($articles as $article) {
                        try {
                            SetupPageUrlsAction::run($article, automaticRedirectsAllowed: $event->automaticRedirectsAllowed);
                        } catch (PageUrlCollisionException $exception) {
                            // Somebody else has the new address. This article keeps answering at its old one.
                            report($exception);
                        }
                    }
                }),
        );
    }
}
