<?php

declare(strict_types=1);

return [
    'delete_bulk_modal' => [
        'heading' => 'Delete these articles?',
        'description' => 'This removes each selected article from public blog listings and feeds, and its address stops loading (404) for visitors. You can restore them from the deleted records filter.',
    ],
    'duplicate' => [
        'label' => 'Duplicate as new draft',
        'heading' => 'Duplicate this article?',
        'description' => 'A copy is made as a draft with its own name and URL. It has no publish or end date.',
        'submit' => 'Duplicate',
        'done' => 'Draft created: :name',
    ],
    'delete_modal' => [
        'heading' => 'Delete this article?',
        'description' => 'This removes the article from public blog listings and feeds, and its address stops loading (404) for visitors. You can restore it from the deleted records filter.',
    ],
    'force_delete_bulk_modal' => [
        'heading' => 'Permanently delete these articles?',
        'description' => 'This permanently removes each selected article and its uploaded media, and its address stops loading (404) for visitors. They cannot be restored from the deleted records filter.',
    ],
];
