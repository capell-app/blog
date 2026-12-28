<?php

declare(strict_types=1);

namespace Capell\Blog\Policies;

use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Policies\Concerns\ResolvesShieldPermission;
use Capell\Admin\Support\SiteScope;
use Capell\Blog\Models\Article;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Illuminate\Foundation\Auth\User;
use Throwable;

final class ArticlePolicy
{
    use ResolvesShieldPermission;

    private const string SUBJECT = 'Article';

    public function viewAny(User $user): bool
    {
        return $this->hasAnyPermission($user, ['view_any', 'view']);
    }

    public function view(User $user, Article $article): bool
    {
        return $this->hasAnyPermission($user, ['view_any', 'view'])
            && $this->canUseArticleSite($user, $article);
    }

    public function create(User $user): bool
    {
        return $this->hasPermission($user, 'create');
    }

    public function update(User $user, Article $article): bool
    {
        return $this->hasPermission($user, 'update')
            && $this->canUseArticleSite($user, $article);
    }

    /**
     * Putting the article live, scheduling it, taking it down, or signing off its review: the same right as
     * for a page.
     */
    public function publish(User $user, Article $article): bool
    {
        return $this->update($user, $article)
            && (SiteScope::isGlobalActor($user)
                || resolve(UserAccess::class)->hasPermission($user, CapellPermission::PublishPage->name()));
    }

    /** Taking down, or bringing back, an article visitors see needs the publish right too; see PageReviewGuard. */
    public function delete(User $user, Article $article): bool
    {
        return $this->hasPermission($user, 'delete')
            && $this->canUseArticleSite($user, $article)
            && ! PageReviewGuard::requiresReview($user, $article);
    }

    public function deleteAny(User $user): bool
    {
        return $this->hasPermission($user, 'delete_any');
    }

    public function restore(User $user, Article $article): bool
    {
        return $this->hasPermission($user, 'restore')
            && $this->canUseArticleSite($user, $article)
            && ! PageReviewGuard::requiresReview($user, $article);
    }

    public function restoreAny(User $user): bool
    {
        return $this->hasPermission($user, 'restore_any');
    }

    public function forceDelete(User $user, Article $article): bool
    {
        return $this->hasPermission($user, 'force_delete')
            && $this->canUseArticleSite($user, $article)
            && ! PageReviewGuard::requiresReview($user, $article);
    }

    public function forceDeleteAny(User $user): bool
    {
        return $this->hasPermission($user, 'force_delete_any');
    }

    public function replicate(User $user, Article $article): bool
    {
        return $this->hasPermission($user, 'replicate')
            && $this->canUseArticleSite($user, $article);
    }

    public function reorder(User $user): bool
    {
        return $this->hasPermission($user, 'reorder');
    }

    /**
     * @param  list<string>  $abilities
     */
    private function hasAnyPermission(User $user, array $abilities): bool
    {
        return array_any($abilities, fn (string $ability): bool => $this->hasPermission($user, $ability));
    }

    private function hasPermission(User $user, string $ability): bool
    {
        if (SiteScope::isGlobalActor($user)) {
            return true;
        }

        try {
            return resolve(UserAccess::class)->hasPermission($user, self::permission($ability, self::SUBJECT));
        } catch (Throwable) {
            return false;
        }
    }

    private function canUseArticleSite(User $user, Article $article): bool
    {
        if ($article->site_id === null || SiteScope::isGlobalActor($user)) {
            return true;
        }

        return resolve(UserAccess::class)->assignedSiteIds($user)->contains($article->site_id);
    }
}
