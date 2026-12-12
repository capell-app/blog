@php
    /** @var \Capell\Blog\Data\ArticleList\PostingRhythmData $rhythm */
    $peak = max(1, $rhythm->peak());
@endphp

<x-filament-widgets::widget>
    <x-filament::section compact>
        <x-slot name="heading">
            {{ __('capell-blog::list.rhythm.heading') }}
        </x-slot>

        <x-slot name="description">
            @if ($rhythm->daysSinceLastPublished === null)
                {{ __('capell-blog::list.rhythm.never_published') }}
            @else
                {{ trans_choice('capell-blog::list.rhythm.last_published', $rhythm->daysSinceLastPublished, ['days' => $rhythm->daysSinceLastPublished]) }}
            @endif
        </x-slot>

        <div
            class="flex h-16 items-end gap-1"
            role="img"
            aria-label="{{ __('capell-blog::list.rhythm.aria', ['total' => $rhythm->total()]) }}"
        >
            @foreach ($rhythm->months as $month => $count)
                <div
                    class="flex-1 rounded-t bg-primary-500/80 dark:bg-primary-400/80"
                    style="height: {{ $count > 0 ? max(8, (int) round($count / $peak * 100)) : 2 }}%"
                    title="{{ __('capell-blog::list.rhythm.bar', ['month' => $month, 'count' => $count]) }}"
                    data-month="{{ $month }}"
                    data-count="{{ $count }}"
                ></div>
            @endforeach
        </div>
        <div
            class="mt-1 flex justify-between text-xs text-gray-500 dark:text-gray-400"
        >
            <span>{{ array_key_first($rhythm->months) }}</span>
            <span>{{ array_key_last($rhythm->months) }}</span>
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
