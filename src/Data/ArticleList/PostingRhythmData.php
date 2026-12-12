<?php

declare(strict_types=1);

namespace Capell\Blog\Data\ArticleList;

use Spatie\LaravelData\Data;

final class PostingRhythmData extends Data
{
    /**
     * @param  array<string, int>  $months  Month label to article count, oldest first.
     */
    public function __construct(
        public readonly array $months,
        public readonly ?int $daysSinceLastPublished,
    ) {}

    public function peak(): int
    {
        return max([0, ...array_values($this->months)]);
    }

    public function total(): int
    {
        return array_sum($this->months);
    }
}
