@php
    /** @var \Capell\Blog\Data\ArticleList\ArticleSeoOverviewData $overview */
    $rows = [
        __('capell-blog::list.seo.total') => $overview->total,
        __('capell-blog::list.seo.missing_description') => $overview->missingDescription,
        __('capell-blog::list.seo.missing_title') => $overview->missingTitle,
        __('capell-blog::list.seo.duplicate_titles') => $overview->duplicateTitles,
    ];
@endphp

<x-filament-widgets::widget>
    <x-filament::section
        compact
        collapsible
        collapsed
    >
        <x-slot name="heading">
            {{ __('capell-blog::list.seo.heading') }}
        </x-slot>

        <x-slot name="description">
            {{ __('capell-blog::list.seo.description') }}
        </x-slot>

        <dl class="grid grid-cols-2 gap-3 sm:grid-cols-4">
            @foreach ($rows as $label => $value)
                <div>
                    <dt class="text-xs text-gray-500 dark:text-gray-400">
                        {{ $label }}
                    </dt>
                    <dd
                        class="text-lg font-semibold text-gray-950 dark:text-white"
                    >
                        {{ number_format($value) }}
                    </dd>
                </div>
            @endforeach
        </dl>
    </x-filament::section>
</x-filament-widgets::widget>
