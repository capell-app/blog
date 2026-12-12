<?php

declare(strict_types=1);

namespace Capell\Blog\Actions;

use Capell\Blog\Data\ArticleList\PostingRhythmData;
use Capell\Blog\Models\Article;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Articles published per month over the last twelve months, plus how many
 * days ago the latest one went live. Months are grouped in PHP so the query
 * stays portable across database drivers.
 */
final class BuildArticlePostingRhythmAction
{
    use AsFake;
    use AsObject;

    public const int MONTHS = 12;

    /**
     * @param  Builder<Article>|null  $query
     */
    public function handle(?Builder $query = null, ?CarbonImmutable $now = null): PostingRhythmData
    {
        $now ??= CarbonImmutable::now();
        $start = $now->startOfMonth()->subMonths(self::MONTHS - 1);
        $base = ($query ?? Article::query())->clone()->published()->whereNotNull('visible_from');

        $months = [];
        for ($month = $start; $month->lessThanOrEqualTo($now); $month = $month->addMonth()) {
            $months[$month->format('Y-m')] = 0;
        }

        $base->clone()
            ->where('visible_from', '>=', $start)
            ->pluck('visible_from')
            ->each(function (mixed $date) use (&$months): void {
                $key = CarbonImmutable::make($date)?->format('Y-m');
                if ($key !== null && array_key_exists($key, $months)) {
                    $months[$key]++;
                }
            });

        $labelled = [];
        foreach ($months as $key => $count) {
            $labelled[CarbonImmutable::createFromFormat('Y-m-d', $key . '-01')?->translatedFormat('M Y') ?? $key] = $count;
        }

        $latest = $base->clone()->max('visible_from');
        $latestDate = is_string($latest) || $latest instanceof DateTimeInterface ? CarbonImmutable::make($latest) : null;

        return new PostingRhythmData(
            months: $labelled,
            daysSinceLastPublished: $latestDate instanceof CarbonImmutable
                ? (int) $latestDate->startOfDay()->diffInDays($now->startOfDay())
                : null,
        );
    }
}
