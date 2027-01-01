<?php

declare(strict_types=1);

use Capell\Blog\Listeners\ArticleTranslationSavedListener;
use Capell\Core\Models\Page;
use Capell\Core\Models\Translation;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;

it('leaves the text of an ordinary page alone, and reads nothing for it', function (): void {
    $originalMorphMap = Relation::morphMap();

    try {
        Relation::morphMap(['page' => Page::class], merge: false);

        $translation = new Translation;
        $translation->translatable_type = 'page';
        $translation->translatable_id = 1;
        $translation->language_id = 1;

        DB::enableQueryLog();
        (new ArticleTranslationSavedListener)($translation);

        expect(DB::getQueryLog())->toBe([]);
    } finally {
        Relation::morphMap($originalMorphMap, merge: false);
    }
});
