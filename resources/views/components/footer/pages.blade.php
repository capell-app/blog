{{-- @blaze-standard-compiler: a class component renders this view directly. --}}
@props([
    'headingClass',
    'pages',
])

<div {{ $attributes->class(['footer-pages']) }}>
    <div class="{{ $headingClass }} mb-4">
        {{ __('capell-blog::generic.recent_articles') }}
    </div>
    <div class="space-y-3 lg:space-y-4">
        @foreach ($pages as $page)
            @php
                $publishDate = $page->getPublishDate();
                $url = $page->pageUrl?->full_url;
            @endphp

            <div @class(['grid', 'grid-cols-4 gap-x-3' => $page->image])>
                @if ($page->image)
                    <a
                        href="{{ $url }}"
                        title="{{ htmlspecialchars(strip_tags($page->translation->label)) }}"
                        wire:navigate
                    >
                        <x-capell::media
                            :square="true"
                            :media="$page->image"
                            size="sm"
                            class="object-cover"
                        />
                    </a>
                @endif

                <a
                    href="{{ $url }}"
                    @class([
                        'focus:text-primary flex flex-col justify-center gap-y-1 text-inherit hover:text-gray-400',
                        'col-span-3 py-0.5' => $page->image,
                    ])
                    wire:navigate
                >
                    <span class="font-semibold">
                        {{ $page->getTranslation('label') }}
                    </span>
                    <time
                        class="float-right mt-0.5 text-xs leading-none font-light tracking-wide whitespace-nowrap opacity-80"
                        title="{{ __('capell-frontend::generic.visible_from', ['date' => \Capell\Core\Support\Dates\DisplayDate::write($publishDate, config()->string('capell-frontend.date_format'))]) }}"
                        datetime="{{ $publishDate->toW3cString() }}"
                    >
                        {{ \Capell\Core\Support\Dates\DisplayDate::write($publishDate, config()->string('capell-frontend.date_format')) }}
                    </time>
                </a>
            </div>
        @endforeach
    </div>
</div>
