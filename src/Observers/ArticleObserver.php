<?php

declare(strict_types=1);

namespace Capell\Blog\Observers;

use Capell\Blog\Actions\ClearBlogContentCacheAction;
use Capell\Blog\Models\Article;
use Capell\Core\Actions\FindPageUrlRestorationConflictAction;
use Capell\Core\Actions\PageSavedAction;
use Capell\Core\Models\PageUrl;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

class ArticleObserver
{
    /**
     * An article with no author, whether new or cleared in the editor, is
     * credited to whoever created the record.
     */
    public function saving(Article $article): void
    {
        if (filled($article->getAttribute('author_id'))) {
            return;
        }

        $creatorId = $article->getAttribute($article->getCreatedByColumn()) ?? auth()->id();

        if (filled($creatorId)) {
            $article->setAttribute('author_id', $creatorId);
        }
    }

    /** A new article visitors would see is a publication, so it needs the publish right. */
    public function creating(Article $article): void
    {
        PageReviewGuard::refuseUnreviewedChange($article);
    }

    public function updating(Article $article): void
    {
        PageReviewGuard::refuseUnreviewedDates($article);
    }

    public function deleting(Article $article): void
    {
        PageReviewGuard::refuseUnreviewedChange($article);
    }

    public function restoring(Article $article): void
    {
        PageReviewGuard::refuseUnreviewedChange($article);

        $conflict = FindPageUrlRestorationConflictAction::run($this->addressesInBin($article));
        if ($conflict instanceof PageUrl) {
            throw ValidationException::withMessages(['url' => __('capell-blog::article.address_in_use', ['url' => $conflict->url])]);
        }
    }

    public function saved(Article $article): void
    {
        $this->clearCache($article);
    }

    public function deleted(Article $article): void
    {
        $this->clearCache($article);
    }

    public function restored(Article $article): void
    {
        PageUrl::onlyTrashed()->whereKey($this->addressesInBin($article)->modelKeys())->restore();
        $this->clearCache($article);

        // As for a page: the sitemap, menus and polls took it for deleted.
        $article->getConnection()->afterCommit(static function () use ($article): void {
            PageSavedAction::run($article, ['_restored' => true]);
        });
    }

    /**
     * Undoing an import puts the address of an article in the bin too. An article that somebody deletes keeps its own, and
     * then an address in the bin is one it gave up earlier.
     *
     * @return Collection<int, PageUrl>
     */
    private function addressesInBin(Article $article): Collection
    {
        $addresses = PageUrl::withTrashed()
            ->where('pageable_type', $article->getMorphClass())
            ->where('pageable_id', $article->getKey())
            ->get();

        return $addresses->contains(static fn (PageUrl $address): bool => ! $address->trashed()) ? new Collection : $addresses;
    }

    private function clearCache(Article $article): void
    {
        ClearBlogContentCacheAction::run($article);
    }
}
