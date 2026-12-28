<?php

declare(strict_types=1);

namespace Capell\Blog\Console\Commands;

use Capell\Blog\Actions\AssignExampleArticleImageAction;
use Capell\Blog\Models\Article;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Tags\Enums\TagTypeEnum;
use Capell\Tags\Models\Tag;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Symfony\Component\Console\Helper\ProgressBar;

class FakerCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'capell:blog-faker {--count=25} {--sites=} {--languages=} {--force}';

    /**
     * @var string
     */
    protected $description = 'Seed fake blog articles and tags across sites.';

    public function handle(): int
    {
        $count = (int) $this->option('count');

        if ($count < 1) {
            $this->error('The --count option must be at least 1.');

            return Command::FAILURE;
        }

        $sites = $this->resolveSites();

        if ($sites->isEmpty()) {
            $this->warn('No sites found. Skipping.');

            return Command::SUCCESS;
        }

        $languages = $this->resolveLanguages();
        $totalArticles = 0;
        $siteTotal = $sites->count();
        $siteNumber = 0;

        $this->info(sprintf(
            'Generating %d fake blog article%s across %d site%s.',
            $count,
            $count === 1 ? '' : 's',
            $siteTotal,
            $siteTotal === 1 ? '' : 's',
        ));

        $sites->each(function (Site $site) use ($count, $languages, $siteTotal, &$siteNumber, &$totalArticles): void {
            $siteNumber++;
            $this->info(sprintf(
                '[%d/%d] Creating %d blog article%s for "%s".',
                $siteNumber,
                $siteTotal,
                $count,
                $count === 1 ? '' : 's',
                $site->name,
            ));

            $articles = Article::factory()
                ->count($count)
                ->site($site)
                ->withTranslations($languages)
                ->withExampleImages()
                ->withTags()
                ->create();

            // Only the articles made here: the others on the site are its owner's.
            $articleIds = $articles->modelKeys();
            $this->backfillExampleImages($articleIds);
            $this->removeLocaleSuffixFromTitles($articleIds);

            $totalArticles += $count;
            $this->info(sprintf('Seeded %d articles in site "%s".', $count, $site->name));
        });

        $tagCount = max(1, (int) floor($count / 5));
        Tag::factory()->count($tagCount)->create(['type' => TagTypeEnum::Page]);
        $this->info(sprintf('Seeded %d extra tags.', $tagCount));

        $this->info(sprintf('Total fake articles created: %d', $totalArticles));

        return Command::SUCCESS;
    }

    /** @param  array<int, int|string>  $articleIds */
    private function backfillExampleImages(array $articleIds): void
    {
        $articles = Article::query()
            ->whereKey($articleIds)
            ->get();

        $articleCount = $articles->count();

        if ($articleCount === 0) {
            return;
        }

        $this->callSilently('vendor:publish', ['--tag' => AssignExampleArticleImageAction::PUBLISH_TAG]);

        $this->line(sprintf('Backfilling example images for %d article%s.', $articleCount, $articleCount === 1 ? '' : 's'));

        $bar = $this->output->createProgressBar($articleCount);

        /** @var ProgressBar $bar */
        $bar->setFormat(' %current%/%max% [%bar%] %percent:3s%% — %message%');
        $bar->setMessage('');

        $articles->each(function (Article $article) use ($bar): void {
            $bar->setMessage(sprintf('article #%s', $article->getKey()));
            AssignExampleArticleImageAction::run($article);
            $bar->advance();
        });

        $bar->finish();
        $this->newLine(2);
    }

    /**
     * The shared translation factory appends the locale to every title, which
     * reads as a defect on a public blog. Seeded articles keep the plain title.
     *
     * @param  array<int, int|string>  $articleIds
     */
    private function removeLocaleSuffixFromTitles(array $articleIds): void
    {
        Article::query()
            ->whereKey($articleIds)
            ->with('translations.language')
            ->each(function (Article $article): void {
                foreach ($article->translations as $translation) {
                    $locale = (string) $translation->language?->locale;
                    $title = (string) $translation->title;

                    if ($locale !== '' && str_ends_with($title, ' ' . $locale)) {
                        $translation->update(['title' => substr($title, 0, -strlen(' ' . $locale))]);
                    }
                }
            });
    }

    /**
     * @return Collection<int, Site>
     */
    private function resolveSites(): Collection
    {
        $names = $this->option('sites');

        if (is_string($names) && $names !== '') {
            $names = explode(',', $names);
        }

        if (is_array($names) && $names !== []) {
            return Site::query()->whereIn('name', $names)->get();
        }

        return Site::query()->get();
    }

    /**
     * @return Collection<int, Language>|null
     */
    private function resolveLanguages(): ?Collection
    {
        $codes = $this->option('languages');

        if (is_string($codes) && $codes !== '') {
            $codes = explode(',', $codes);
        }

        if (is_array($codes) && $codes !== []) {
            return Language::query()->whereIn('code', $codes)->get();
        }

        return null;
    }
}
