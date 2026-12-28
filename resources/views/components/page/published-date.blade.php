@props(['date'])
<time
    datetime="{{ $date->toW3cString() }}"
    {{ $attributes->class('published-date text-sm leading-none font-medium tracking-tight text-gray-500 dark:text-[var(--foundation-muted-fg)]') }}
>
    {{ __('capell-frontend::generic.visible_from', ['date' => \Capell\Core\Support\Dates\DisplayDate::write($date, config()->string('capell-frontend.date_format'))]) }}
</time>
