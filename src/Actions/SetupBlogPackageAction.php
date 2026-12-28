<?php

declare(strict_types=1);

namespace Capell\Blog\Actions;

use Capell\Core\Contracts\PackageLifecycleAction;
use Capell\Core\Contracts\ProgressReporter;
use Capell\Core\Data\PackageData;
use Capell\Core\Support\Install\NullProgressReporter;
use Capell\LayoutBuilder\Support\Creator\KeptRecords;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class SetupBlogPackageAction implements PackageLifecycleAction
{
    use AsFake;
    use AsObject;

    public function handle(PackageData $package, array $arguments = [], ?ProgressReporter $reporter = null): void
    {
        $reporter ??= new NullProgressReporter;

        $kept = KeptRecords::during(static function (): void {
            SeedBlogPublishingSurfaceAction::run();
        });

        $reporter->report('Capell Blog setup successfully.');

        foreach ($kept->lines() as $line) {
            $reporter->report($line);
        }
    }
}
