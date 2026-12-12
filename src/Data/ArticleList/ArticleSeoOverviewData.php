<?php

declare(strict_types=1);

namespace Capell\Blog\Data\ArticleList;

use Spatie\LaravelData\Data;

final class ArticleSeoOverviewData extends Data
{
    public function __construct(
        public readonly int $total,
        public readonly int $missingDescription,
        public readonly int $missingTitle,
        public readonly int $duplicateTitles,
    ) {}
}
