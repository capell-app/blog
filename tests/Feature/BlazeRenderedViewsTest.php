<?php

declare(strict_types=1);

use Illuminate\Support\Facades\View;
use Livewire\Blaze\Blaze;
use Symfony\Component\Finder\Finder;

// Blaze turns a component view into a function definition, so a class component that
// renders that view directly prints nothing. Those views must keep the standard compiler.

/** @return array<string, array{string}> */
function blogClassBackedViews(): array
{
    $views = [];

    foreach (Finder::create()->files()->in(dirname(__DIR__, 2) . '/src')->name('*.php') as $file) {
        preg_match_all("/'capell-blog::(components\.[a-z0-9._-]+)'/", $file->getContents(), $matches);

        foreach ($matches[1] as $view) {
            $views[$view] = [$view];
        }
    }

    ksort($views);

    return $views;
}

it('keeps views that class components render directly on the standard Blade compiler', function (string $view): void {
    $path = View::getFinder()->find('capell-blog::' . $view);

    expect(Blaze::optimize()->shouldCompile($path))->toBeFalse($view . ' needs the @blaze-standard-compiler marker');
})->with(blogClassBackedViews());

it('finds the views Blog class components render', function (): void {
    expect(array_keys(blogClassBackedViews()))->toContain(
        'components.article-meta',
        'components.widget.page.archives',
        'components.widget.page.article',
        'components.widget.tag.tags',
    );
});

it('gives every fixed dark text colour on the article page a readable dark mode colour', function (string $view): void {
    $source = (string) file_get_contents(View::getFinder()->find('capell-blog::' . $view));
    preg_match_all('/"([^"]*)"/', $source, $attributes);

    $unreadable = array_values(array_filter(
        $attributes[1],
        static fn (string $classes): bool => preg_match('/(?<![:\w-])text-(slate|gray)-(500|600|700|800|900|950)\b/', $classes) === 1
            && ! str_contains($classes, 'dark:text-'),
    ));

    expect($unreadable)->toBe([]);
})->with([
    'components.widget.page.article',
    'components.page.published-date',
    'components.page.author',
]);
