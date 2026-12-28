<?php

declare(strict_types=1);

namespace Capell\Blog\View\Components\Footer;

use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Frontend\Facades\Frontend;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Support\Collection;
use Illuminate\View\Component;

class Pages extends Component
{
    /**
     * @var Collection<array-key, mixed>
     */
    public Collection $pages;

    /**
     * @param  array<array-key, mixed>  $item
     */
    public function __construct(public array $item)
    {
        $language = Frontend::language();
        $site = Frontend::site();

        if (! $language instanceof Language || ! $site instanceof Site) {
            $this->pages = collect();

            return;
        }

        $preparedPages = Frontend::getFrontendData('blog.latest_articles');

        if ($preparedPages instanceof Collection) {
            $this->pages = $preparedPages->take(3);

            return;
        }

        if ($preparedPages instanceof LengthAwarePaginator) {
            $this->pages = collect($preparedPages->items())->take(3);

            return;
        }

        $this->pages = collect();
    }

    /** Nothing at all, heading included, until there is an article to show. */
    public function render(): ViewContract|string
    {
        $pages = $this->pages->filter(static fn (mixed $page): bool => filled(data_get($page, 'pageUrl.full_url')));

        if ($pages->isEmpty()) {
            return '';
        }

        return view('capell-blog::components.footer.pages', [
            ...$this->item,
            'pages' => $pages,
        ]);
    }
}
