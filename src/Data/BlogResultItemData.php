<?php

declare(strict_types=1);

namespace Capell\Blog\Data;

use Capell\Core\Actions\PublicRead\ResolvePublicPageTextAction;
use Capell\Core\Actions\ResolveImageSourceDataAction;
use Capell\Core\Contracts\Media\MediaContract;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Data\ImageSourceData;
use Capell\Core\Models\Translation;
use Capell\Frontend\Support\View\PublicModelMeta;
use Illuminate\Database\Eloquent\Model;
use Spatie\LaravelData\Data;

final class BlogResultItemData extends Data
{
    public function __construct(
        public readonly ?Model $author = null,
        public readonly mixed $image = null,
        public readonly ?string $url = null,
        public readonly ?Model $translation = null,
        public readonly bool $squareImage = false,
        public readonly string $publishDatePosition = 'top',
        public readonly ?string $summary = null,
    ) {}

    public static function blank(): self
    {
        return new self;
    }

    public static function fromModel(Model $item, ?bool $textHidden = null): self
    {
        $translation = self::loadedRelation($item, 'translation');
        $pageUrl = self::loadedRelation($item, 'pageUrl');

        return new self(
            author: self::loadedRelation($item, 'author'),
            image: self::image($item),
            url: is_string($pageUrl?->getAttribute('url')) && $pageUrl->getAttribute('url') !== ''
                ? (string) $pageUrl->getAttribute('full_url')
                : null,
            translation: $translation,
            squareImage: (bool) PublicModelMeta::get($item, 'square_image', false),
            publishDatePosition: (string) PublicModelMeta::get($translation, 'publish_date_position', 'top'),
            summary: $item instanceof Pageable && $translation instanceof Translation
                ? ResolvePublicPageTextAction::run($item, $translation, $textHidden)->summary
                : null,
        );
    }

    /**
     * An article saved without choosing a picture still stores an image source with nothing in it.
     * Passing that on would reserve space for a picture that never appears.
     */
    private static function image(Model $item): mixed
    {
        $source = self::loadedRelation($item, 'image') ?? PublicModelMeta::get($item, 'image_source');
        $image = $source instanceof ImageSourceData
            ? $source
            : ResolveImageSourceDataAction::run($source, $source instanceof MediaContract ? $source : null);

        return $image?->isRenderable() === true ? $source : null;
    }

    private static function loadedRelation(Model $model, string $relation): ?Model
    {
        if (! $model->relationLoaded($relation)) {
            return null;
        }

        $relatedModel = $model->getRelation($relation);

        return $relatedModel instanceof Model ? $relatedModel : null;
    }
}
