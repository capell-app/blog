<?php

declare(strict_types=1);

use Capell\Blog\Support\Creator\BlogCreator;
use Capell\Core\Models\Language;
use Capell\LayoutBuilder\Actions\InstallPackageAction;
use Capell\LayoutBuilder\Actions\ResolveWidgetPickerPreviewAction;
use Capell\LayoutBuilder\Enums\WidgetSourceEnum;

it('describes the lists of articles in the picker as lists of articles', function (): void {
    // Bug caught: Popular Articles is drawn by the list of newest pages, and the picker said "Lists the newest pages".
    InstallPackageAction::run();
    Language::factory()->create();
    $creator = resolve(BlogCreator::class);

    foreach (['Popular Articles' => $creator->createPopularArticlesWidget(), 'Latest Articles' => $creator->createLatestArticlesWidget()] as $name => $widget) {
        $card = ResolveWidgetPickerPreviewAction::run($widget->load('blueprint'));

        expect($card->name)->toBe($name)
            ->and($card->description)->toContain('articles')->not->toContain('pages')
            ->and($card->source)->toBe(WidgetSourceEnum::Automatic);
    }
});
