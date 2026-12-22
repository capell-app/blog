@props([
    'author',
    'profileImage' => null,
])

@php
    $withDarkMode = (bool) (($theme ?? null)?->withDarkMode ?? false);
@endphp

@if ($author)
    <div {{ $attributes->class('page-author flex items-center gap-5') }}>
        @if ($profileImage)
            <x-capell::media
                :media="$profileImage"
                fit="crop"
                :width="120"
                class="h-12 w-12 flex-shrink-0 rounded-lg bg-white object-cover object-center"
                loading="lazy"
                alt=""
                aria-hidden="true"
            />
        @else
            <span
                aria-hidden="true"
                class="bg-primary/10 text-primary flex h-12 w-12 flex-shrink-0 items-center justify-center rounded-lg text-sm font-semibold uppercase dark:text-[var(--foundation-heading-fg)]"
            >
                {{ Str::of($author->name)->trim()->substr(0, 1) }}
            </span>
        @endif

        <div class="leading-tight tracking-wide">
            <span
                class="text-secondary widget text-sm font-semibold dark:text-[var(--foundation-heading-fg)]"
            >
                {{ $author->name }}
            </span>

            @if ($author->bio)
                <div
                    @class([
                    'prose text-sm leading-tight font-light text-gray-500 dark:text-[var(--foundation-muted-fg)] [&>:first-child]:mt-0 [&>:last-child]:mb-0',
                    'dark:prose-invert' => $withDarkMode,
                ])
                >
                    {!! nl2br(e($author->bio)) !!}
                </div>
            @endif
        </div>
    </div>
@endif
