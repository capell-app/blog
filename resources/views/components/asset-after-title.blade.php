{{-- @blaze-standard-compiler: a class component renders this view directly. --}}
<div
    class="capell-asset-after-title @sm:flex-nowrap flex justify-between gap-x-4 gap-y-2"
>
    @if ($tags?->isNotEmpty())
        <x-capell-blog::page.tags
            :$tagLinks
            class="mt-2 text-xs font-normal text-gray-500"
        />
    @endif

    @if ($publishDate && $publishDatePosition === 'bottom')
        {{ $publishDateOutput($publishDate, '@sm/item:sm mb-1 mt-auto') }}
    @endif
</div>
