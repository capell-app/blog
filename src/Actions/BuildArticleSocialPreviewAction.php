<?php

declare(strict_types=1);

namespace Capell\Blog\Actions;

use Capell\Blog\Models\Article;
use Capell\Core\Contracts\Media\MediaContract;
use Capell\Core\Models\Translation;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * What a search result or a shared link shows for an article: the SEO title and description from its first
 * translation (falling back to the article title and excerpt), cut to the length most platforms show, and the
 * featured image. Limits are the common display widths, not a promise about any one platform.
 */
final class BuildArticleSocialPreviewAction
{
    use AsFake;
    use AsObject;

    public const int TITLE_LIMIT = 60;

    public const int DESCRIPTION_LIMIT = 160;

    /**
     * @return array{title: string, description: string, image: ?string, host: string, title_cut: bool, description_cut: bool}
     */
    public function handle(Article $article): array
    {
        $translation = $article->translation()->first();
        $title = $this->text($translation, 'title') ?: $this->text($translation, 'seo_title') ?: $this->fallbackTitle($article, $translation);
        $description = $this->text($translation, 'description') ?: $this->text($translation, 'summary');
        $image = $article->image;

        return [
            'title' => Str::limit($title, self::TITLE_LIMIT, '…'),
            'description' => Str::limit($description, self::DESCRIPTION_LIMIT, '…'),
            'image' => $image instanceof MediaContract ? $image->getUrl() : null,
            'host' => $this->host($article),
            'title_cut' => mb_strlen($title) > self::TITLE_LIMIT,
            'description_cut' => mb_strlen($description) > self::DESCRIPTION_LIMIT,
        ];
    }

    private function fallbackTitle(Article $article, ?Translation $translation): string
    {
        $title = $translation?->title;

        return is_string($title) && $title !== '' ? $title : $article->name;
    }

    private function text(?Translation $translation, string $key): string
    {
        $meta = $translation?->meta;
        $value = is_array($meta) ? ($meta[$key] ?? '') : '';

        return is_string($value) ? trim($value) : '';
    }

    private function host(Article $article): string
    {
        $domain = $article->site?->defaultDomain?->domain;

        return is_string($domain) ? $domain : '';
    }
}
