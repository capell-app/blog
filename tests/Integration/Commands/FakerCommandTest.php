<?php

declare(strict_types=1);

use Capell\Blog\Models\Article;
use Capell\Core\Models\SiteDomain;
use Faker\Generator;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;

describe('capell:blog-faker command', function (): void {
    it('requires a positive count', function (): void {
        $this->artisan('capell:blog-faker', [
            '--count' => 0,
        ])
            ->expectsOutput('The --count option must be at least 1.')
            ->assertExitCode(Command::FAILURE);

        expect(Article::query()->count())->toBe(0);
    });

    it('skips seeding when no sites exist', function (): void {
        $this->artisan('capell:blog-faker', [
            '--count' => 2,
        ])
            ->expectsOutput('No sites found. Skipping.')
            ->assertExitCode(Command::SUCCESS);

        expect(Article::query()->count())->toBe(0);
    });

    it('seeds articles with example image source URLs', function (): void {
        SiteDomain::factory()->default()->create();

        $this->artisan('capell:blog-faker', [
            '--count' => 3,
        ])
            ->expectsOutput('Generating 3 fake blog articles across 1 site.')
            ->expectsOutputToContain('[1/1] Creating 3 blog articles')
            ->expectsOutput('Backfilling example images for 3 articles.')
            ->expectsOutputToContain('Total fake articles created: 3')
            ->assertExitCode(Command::SUCCESS);

        expect(Article::query()->count())->toBe(3)
            ->and(Article::query()->get()->map(fn (Article $article): mixed => $article->getMeta('image_source.url')))
            ->each->toStartWith('/vendor/capell-blog/demo-media/blog-examples-');
    });

    it('seeds article titles without the locale suffix', function (): void {
        SiteDomain::factory()->default()->create();

        $this->artisan('capell:blog-faker', ['--count' => 2])->assertExitCode(Command::SUCCESS);

        $titles = Article::query()->with('translations.language')->get()
            ->flatMap(fn (Article $article) => $article->translations)
            ->filter(fn ($translation): bool => $translation->language?->locale !== null);

        expect($titles)->not->toBeEmpty()
            ->and($titles->filter(fn ($translation): bool => str_ends_with((string) $translation->title, ' ' . $translation->language?->locale)))->toBeEmpty();
    });

    it('leaves the articles that were there before alone', function (): void {
        $site = SiteDomain::factory()->default()->create()->site;
        $ours = Article::factory()->site($site)->withTranslations()->create();
        $words = $ours->translations()->with('language')->firstOrFail();
        $words->update(['title' => 'Our article ' . $words->language?->locale]);
        $meta = $ours->refresh()->meta;
        Model::preventLazyLoading(false);

        $this->artisan('capell:blog-faker', ['--count' => 1])->assertExitCode(Command::SUCCESS);

        expect($ours->refresh()->meta)->toBe($meta)
            ->and($words->refresh()->title)->toBe('Our article ' . $words->language?->locale)
            ->and(Article::query()->count())->toBe(2);
    });
});

it('makes every article although the random titles repeat', function (): void {
    SiteDomain::factory()->default()->create();
    $titles = resolve(Generator::class);
    $titles->addProvider(new class
    {
        private int $calls = 0;

        public function realTextBetween(int $minNbChars = 160, int $maxNbChars = 200, int $indexSize = 2): string
        {
            return ++$this->calls < 4 ? 'The same words again' : 'Other words number ' . $this->calls;
        }
    });

    $this->artisan('capell:blog-faker', ['--count' => 3])->assertExitCode(Command::SUCCESS);

    expect(Article::query()->pluck('name')->unique())->toHaveCount(3);
});
