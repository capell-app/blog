<?php

declare(strict_types=1);

namespace Capell\Blog\Bridges\SiteDiscovery;

use Capell\Blog\Enums\RobotsDirective;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Language;
use Capell\Frontend\Actions\ResolvePageRobotsDirectivesAction;

/**
 * Whether a page may be put in front of search engines: neither it nor its page type is hidden, and neither the page
 * nor its translation asks not to be indexed.
 */
final class SearchListing
{
    /**
     * Needs the page's blueprint and translations loaded.
     */
    public static function allows(Pageable $page, Language $language): bool
    {
        if (($page->meta['hidden'] ?? null) === true || ($page->blueprint?->meta['hidden'] ?? null) === true) {
            return false;
        }

        return ! in_array(RobotsDirective::NoIndex->value, ResolvePageRobotsDirectivesAction::run($page, $language), true);
    }
}
