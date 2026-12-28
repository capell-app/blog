<?php

declare(strict_types=1);

namespace Capell\Blog\Actions;

use Capell\Blog\Models\Article;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\LayoutBuilder\Actions\AddHeroWidgetToLayoutAction;
use Capell\LayoutBuilder\Actions\CreateHeroWidgetAction;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\Creator\DemoCreator;
use Capell\LayoutBuilder\Support\Creator\DemoFingerprint;
use Capell\LayoutBuilder\Support\Creator\InstalledRecord;
use Capell\LayoutBuilder\Support\Creator\KeptRecords;
use Capell\LayoutBuilder\Support\Creator\TypeCreator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class CreateBlogHeroDemoContentAction
{
    use AsFake;
    use AsObject;

    /** The mark on a blog page for the slide that the demo placed there, so that one somebody changed or removed stays so. */
    private const string SLIDE_MARK = 'blog_hero_slide_fingerprint';

    public function handle(Site $site): void
    {
        $blogPage = $this->blogPage($site);
        $blogHeroWidget = $this->heroWidget(
            'blog-hero',
            __('capell-blog::generic.blog'),
            'small',
            [
                'background_color' => '#f8fafc',
                'carousel_arrows' => false,
                'carousel_auto_play' => false,
                'carousel_pagination' => false,
                'color' => 'light',
                'content_align' => 'left',
                'content_width' => 'balanced',
                'hero_background' => [
                    'mode' => 'custom',
                    'background_color' => '#f4f7fb',
                    'overlay_style' => 'mesh',
                    'overlay_opacity' => 0.2,
                    'accent_color' => '#315f8f',
                    'accent_color_alt' => '#8db9dc',
                ],
                'media_size' => 'compact',
                'media_position' => 'right',
            ],
        );
        $this->heroWidget('article-hero', __('capell-blog::generic.article'));

        if ($blogPage instanceof Page && $blogPage->layout instanceof Layout) {
            $this->addHeroToLayout($blogHeroWidget, $blogPage->layout);

            // A layout that somebody took the hero out of shows no slides.
            if (CapellCore::hasAsset('Section') && in_array($blogHeroWidget->key, $blogPage->layout->widgets, true)) {
                $this->placeSlide($blogHeroWidget, $blogPage);
            }

            $this->applyBlogHeroMeta($blogPage);
        }

        $this->applyArticleHeroMeta($site);
    }

    /**
     * Every site shares these widgets, so the demo writes one only while nobody has changed it.
     *
     * @param  array<string, mixed>  $meta
     */
    private function heroWidget(string $key, string $name, string $height = '', array $meta = []): Widget
    {
        $widget = Widget::query()->firstOrNew(['key' => $key]);

        if (! InstalledRecord::mayWrite($widget, InstalledRecord::SETUP)) {
            return $widget;
        }

        return DB::transaction(static function () use ($key, $name, $height, $meta): Widget {
            $widget = CreateHeroWidgetAction::run($key, $name, $height, $meta);
            InstalledRecord::record($widget, InstalledRecord::SETUP);

            return $widget;
        });
    }

    /** Adds the hero to a layout as Blog's setup left it. One that somebody arranged stays, with a hero or without. */
    private function addHeroToLayout(Widget $widget, Layout $layout): void
    {
        if (in_array($widget->key, $layout->widgets, true) || ! InstalledRecord::mayWrite($layout)) {
            return;
        }

        DB::transaction(static function () use ($widget, $layout): void {
            AddHeroWidgetToLayoutAction::run($widget, $layout);
            InstalledRecord::record($layout);
        });
    }

    /** Gives a blog page without slides its first one. The slides of a page that has any are its owner's. */
    private function placeSlide(Widget $widget, Page $page): void
    {
        $slides = $this->slides($widget, $page);

        if ($slides !== [] || DemoFingerprint::isMarked($page, self::SLIDE_MARK)) {
            if (! DemoFingerprint::matches($page, $slides, self::SLIDE_MARK)) {
                KeptRecords::note($page);
            }

            return;
        }

        DB::transaction(function () use ($widget, $page): void {
            resolve(TypeCreator::class)->createDefaultContentType();
            resolve(DemoCreator::class)->createSlide(
                $widget,
                $page,
                'hero',
                __('capell-blog::generic.blog'),
                '<p>' . __('capell-blog::generic.blog_intro') . '</p>',
            );
            DemoFingerprint::mark($page, $this->slides($widget, $page), self::SLIDE_MARK);
            $page->saveQuietly();
        });
    }

    /** @return array<string, mixed> What somebody can change in the slides of this page, wherever they stand on it. */
    private function slides(Widget $widget, Page $page): array
    {
        return $widget->assets()
            ->where('pageable_id', $page->getKey())
            ->where('pageable_type', $page->getMorphClass())
            ->with('asset')
            ->orderBy('id')
            ->get()
            ->mapWithKeys(static fn (WidgetAsset $slide): array => ['slide ' . $slide->id => [
                ...$slide->only(['container', 'occurrence', 'order', 'meta', 'asset_type', 'asset_id']),
                'name' => $slide->asset?->getAttribute('name'),
                'section' => $slide->asset?->getAttribute('meta'),
                'translations' => $slide->asset instanceof Model ? Translation::query()
                    ->where('translatable_type', $slide->asset->getMorphClass())
                    ->where('translatable_id', $slide->asset->getKey())
                    ->orderBy('language_id')
                    ->get()
                    ->map(static fn (Translation $translation): array => $translation->only(['language_id', 'title', 'content', 'meta']))
                    ->all() : [],
            ]])
            ->all();
    }

    private function blogPage(Site $site): ?Page
    {
        return Page::query()
            ->with(['layout', 'translations', 'blueprint'])
            ->where('site_id', $site->id)
            ->whereRelation('blueprint', 'key', 'blog')
            ->first();
    }

    private function applyBlogHeroMeta(Page $page): void
    {
        $page->translations->each(function (Model $translation) use ($page): void {
            $this->mergeTranslationHero($page, $translation, '<p>' . __('capell-blog::generic.blog_intro') . '</p>', __('capell-blog::generic.blog'));
        });
    }

    private function applyArticleHeroMeta(Site $site): void
    {
        Article::query()
            ->with(['translations'])
            ->where('site_id', $site->id)
            ->get()
            ->each(function (Article $article): void {
                $article->translations->each(function (Model $translation) use ($article): void {
                    $this->mergeArticleTranslationHero($article, $translation);
                });
            });
    }

    private function mergeArticleTranslationHero(Article $article, Model $translation): void
    {
        if (! $translation instanceof Translation) {
            return;
        }

        $this->mergeTranslationHero($article, $translation, '<h1>' . $translation->title . '</h1>');
    }

    private function mergeTranslationHero(Article|Page $owner, Model $translation, string $hero, ?string $heroTitle = null): void
    {
        if (! $translation instanceof Translation) {
            return;
        }

        $meta = $translation->meta ?? [];

        // The hero text of a page or an article is its owner's: the demo fills only one that is empty.
        if (filled($meta['hero'] ?? null)) {
            if ($meta['hero'] !== $hero) {
                KeptRecords::note($owner);
            }

            return;
        }

        $meta['hero'] = $hero;

        if ($heroTitle !== null && blank($meta['hero_title'] ?? null)) {
            $meta['hero_title'] = $heroTitle;
        }

        $translation->forceFill([
            'meta' => $meta,
        ])->save();
    }
}
