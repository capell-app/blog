<?php

declare(strict_types=1);

use Capell\Blog\Actions\EnsureArticlePublishingDefaultsAction;
use Capell\Core\Enums\LayoutEnum;
use Capell\Core\Models\Layout;

it('leaves the sidebar of a layout the site has already as it is', function (): void {
    $layout = Layout::query()->create([
        'name' => 'Default',
        'key' => LayoutEnum::Default->value,
        'containers' => [
            'sidebar' => [
                'widgets' => [
                    ['widget_key' => 'siblings'],
                    ['widget_key' => 'latest-pages'],
                ],
            ],
        ],
    ]);

    Layout::query()->create([
        'name' => 'Results',
        'key' => LayoutEnum::Results->value,
        'containers' => [
            'sidebar' => [
                'widgets' => [
                    ['widget_key' => 'latest-pages'],
                ],
            ],
        ],
    ]);

    EnsureArticlePublishingDefaultsAction::run();

    $containers = blogTestArray($layout->refresh()->containers);
    $sidebarWidgetKeys = array_column(blogTestContainerWidgets($containers, 'sidebar'), 'widget_key');

    expect($sidebarWidgetKeys)->toBe(['siblings', 'latest-pages']);
});
