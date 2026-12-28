<?php

declare(strict_types=1);

namespace Capell\Blog\Enums;

enum WidgetComponentEnum: string
{
    case Archives = 'capell-blog::widget.page.archives';
    case Article = 'capell-blog::widget.page.article';
    case PageRelated = 'capell-blog::widget.page.related';
    case Tags = 'capell-blog::widget.tag.tags';

    /** The icon in the Add widget window. */
    public function icon(): string
    {
        return match ($this) {
            self::Archives => 'heroicon-o-archive-box',
            self::Article => 'heroicon-o-newspaper',
            self::PageRelated => 'heroicon-o-link',
            self::Tags => 'heroicon-o-tag',
        };
    }
}
