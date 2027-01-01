<?php

declare(strict_types=1);

use Capell\Blog\Enums\WidgetComponentEnum;
use Capell\LayoutBuilder\Enums\WidgetSourceEnum;
use Capell\LayoutBuilder\Support\Widgets\WidgetPickerCopyRegistry;

it('says where what each of its widgets shows comes from', function (): void {
    // Bug caught: somebody looks for the place to add articles to a list that fills itself.
    $copy = resolve(WidgetPickerCopyRegistry::class);

    foreach (WidgetComponentEnum::cases() as $widget) {
        expect($copy->forComponent($widget->value)['source'] ?? null)
            ->toBe($widget === WidgetComponentEnum::Article ? WidgetSourceEnum::Page : WidgetSourceEnum::Automatic);
    }
});
