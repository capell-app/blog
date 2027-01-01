<?php

declare(strict_types=1);

use Capell\Blog\Models\Article;
use Carbon\CarbonInterface;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Route;
use Workbench\App\Actions\AssertScreenshotFixtureEnvironmentAction;

// The example articles are dated from today, so the month of the archive moves on with them.
// The workbench answers every /screenshot-fixtures/blog/{screen} itself, so this address has one part more.
Route::middleware('web')->get('/screenshot-fixtures/blog/archive/newest', static function (): RedirectResponse {
    resolve(AssertScreenshotFixtureEnvironmentAction::class)->handle();

    $publishedAt = Article::query()->where('meta->screenshot_fixture', 'blog-screenshot')->latest('visible_from')->firstOrFail()->visible_from;
    throw_unless($publishedAt instanceof CarbonInterface, RuntimeException::class, 'The Blog archive picture needs a published example article.');

    return redirect('/blog/archives/' . $publishedAt->format('Y-m')); // locale-gate: machine-format
});
