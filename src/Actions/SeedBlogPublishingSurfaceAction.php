<?php

declare(strict_types=1);

namespace Capell\Blog\Actions;

use Capell\Blog\Data\BlogPublishingSurfaceRequestData;
use Capell\Core\Models\Site;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * @method static void run()
 */
class SeedBlogPublishingSurfaceAction
{
    use AsFake;
    use AsObject;

    public function handle(): void
    {
        EnsureArticlePublishingDefaultsAction::run();

        Site::with('languages')->each(function (Site $site): void {
            EnsureBlogPublishingSurfaceAction::run(
                new BlogPublishingSurfaceRequestData(
                    site: $site,
                    languages: $site->getAllLanguages(),
                ),
            );
            // One at a time: each site reads its own domains, which a batch may not load on demand.
        }, 1);
    }
}
