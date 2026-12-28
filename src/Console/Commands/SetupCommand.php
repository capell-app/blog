<?php

declare(strict_types=1);

namespace Capell\Blog\Console\Commands;

use Capell\Blog\Actions\SetupBlogPackageAction;
use Capell\Blog\Providers\BlogServiceProvider;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Install\ConsoleProgressReporter;
use Illuminate\Console\Command;

class SetupCommand extends Command
{
    protected $description = 'Setup blog package';

    protected $signature = 'capell:blog-setup
        {--user= : Ignored — accepted for compatibility with capell:install}
        {--sites= : Ignored — accepted for compatibility with capell:install}
        {--languages= : Ignored — accepted for compatibility with capell:install}
        {--url= : Ignored — accepted for compatibility with capell:install}
    ';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $this->newLine();
        SetupBlogPackageAction::run(CapellCore::getPackage(BlogServiceProvider::$packageName), [], new ConsoleProgressReporter($this));

        return self::SUCCESS;
    }
}
