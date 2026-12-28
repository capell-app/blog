<?php

declare(strict_types=1);

namespace Capell\Blog\Data;

use Capell\Core\Actions\PublicRead\ResolvePublicPageTextAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Translation;
use Illuminate\Database\Eloquent\Model;
use Spatie\LaravelData\Data;

final class ArticleNeighborLinkData extends Data
{
    public function __construct(
        public readonly string $url,
        public readonly string $title,
        public readonly string $label,
        public readonly ?string $summary = null,
    ) {}

    public static function fromPage(?Pageable $page): ?self
    {
        if (! $page instanceof Model) {
            return null;
        }

        $pageUrl = ArticleWidgetRenderData::loadedRelation($page, 'pageUrl');
        $translation = ArticleWidgetRenderData::loadedRelation($page, 'translation');

        if (! $pageUrl instanceof Model || ! $translation instanceof Model) {
            return null;
        }

        $urlPath = $pageUrl->getAttribute('url');
        if (! is_string($urlPath) || $urlPath === '') {
            return null;
        }

        $url = $pageUrl->getAttribute('full_url');
        $title = $translation->getAttribute('title');
        $label = $translation->getAttribute('label');

        if (! is_string($url) || $url === '' || ! is_string($title) || $title === '' || ! is_string($label) || $label === '') {
            return null;
        }

        // The layout says whether the page's text is hidden, and so whether a summary may be made from it.
        $page->loadMissing('layout');
        $summary = $translation instanceof Translation ? ResolvePublicPageTextAction::run($page, $translation)->summary : null;

        return new self(
            url: $url,
            title: $title,
            label: $label,
            summary: is_string($summary) && $summary !== '' ? $summary : null,
        );
    }
}
