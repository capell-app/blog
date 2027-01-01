<?php

declare(strict_types=1);

// Outcome: each block of the footer fills its own column.
it('leaves the width of the blog footer blocks to the theme', function (string $view): void {
    $contents = file_get_contents(__DIR__ . '/../../resources/views/components/footer/' . $view . '.blade.php');

    // The footer is a grid: a percentage here is taken from the block's own column.
    expect($contents)->toBeString()->not->toMatch('/\bw-\[\d+%\]/');
})->with(['pages', 'tags']);
