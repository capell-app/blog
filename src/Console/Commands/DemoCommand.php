<?php

declare(strict_types=1);

namespace Capell\Blog\Console\Commands;

use Capell\Blog\Actions\AssignExampleArticleImageAction;
use Capell\Blog\Actions\CreateBlogDemoArticlesAction;
use Capell\Core\Models\Site;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

final class DemoCommand extends Command
{
    protected $signature = 'capell:blog-demo {--sites=} {--languages=} {--force}';

    protected $description = 'Seed demo blog articles, tags, and hero content.';

    public function handle(): int
    {
        $this->info('Starting blog demo content.');

        $siteNames = $this->siteNames();
        $this->createArticles($siteNames);

        $this->info('Starting blog hero demo content.');

        $heroExitCode = $this->call('capell:hero-demo', $siteNames === [] ? [] : ['--sites' => implode(',', $siteNames)]);

        if ($heroExitCode === self::SUCCESS) {
            $this->info('Blog demo content complete.');
        }

        return $heroExitCode;
    }

    /** @return list<string> Given as a list by the installer, and with commas by a person. */
    private function siteNames(): array
    {
        $names = $this->option('sites');
        $names = is_array($names) ? $names : explode(',', (string) $names);

        return array_values(array_filter(
            array_map(static fn (mixed $name): string => trim((string) $name), $names),
            static fn (string $name): bool => $name !== '',
        ));
    }

    /** @param  list<string>  $names */
    private function createArticles(array $names): void
    {
        $sites = Site::query()->when($names !== [], fn (Builder $query): Builder => $query->whereIn('name', $names))->get();

        if ($sites->isEmpty()) {
            $this->warn('No sites found. Skipping.');

            return;
        }

        $this->callSilently('vendor:publish', ['--tag' => AssignExampleArticleImageAction::PUBLISH_TAG]);

        foreach ($sites as $site) {
            $this->info(sprintf('Articles added to "%s": %d.', $site->name, CreateBlogDemoArticlesAction::run($site)));
        }
    }
}
