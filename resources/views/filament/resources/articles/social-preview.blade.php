@php
    /** @var array{title: string, description: string, image: ?string, host: string, title_cut: bool, description_cut: bool} $card */
@endphp

<div data-article-social-preview>
    <x-filament::section compact>
        <x-slot name="heading">
            {{ __('capell-blog::list.editor.preview.label') }}
        </x-slot>

        <x-slot name="description">
            {{ __('capell-blog::list.editor.preview.hint') }}
        </x-slot>

        @if ($card['image'])
            <img
                src="{{ $card['image'] }}"
                alt=""
                loading="lazy"
                style="aspect-ratio: 1.91 / 1; width: 100%; object-fit: cover"
            />
        @endif

        <p class="text-xs text-gray-500 dark:text-gray-400">
            {{ $card['host'] }}
        </p>
        <p class="text-sm font-semibold text-gray-950 dark:text-white">
            {{ $card['title'] }}
        </p>
        <p class="text-sm text-gray-600 dark:text-gray-400">
            {{ $card['description'] !== '' ? $card['description'] : __('capell-blog::list.editor.preview.none') }}
        </p>

        @if ($card['title_cut'])
            <x-filament::badge color="warning">
                {{ __('capell-blog::list.editor.preview.title_cut', ['count' => \Capell\Blog\Actions\BuildArticleSocialPreviewAction::TITLE_LIMIT]) }}
            </x-filament::badge>
        @endif

        @if ($card['description_cut'])
            <x-filament::badge color="warning">
                {{ __('capell-blog::list.editor.preview.description_cut', ['count' => \Capell\Blog\Actions\BuildArticleSocialPreviewAction::DESCRIPTION_LIMIT]) }}
            </x-filament::badge>
        @endif
    </x-filament::section>
</div>
