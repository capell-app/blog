<?php

declare(strict_types=1);

return [
    'address_in_use' => 'This article cannot be restored, because something else has the address :url now.',
    'delete_bulk_modal' => [
        'heading' => 'Delete these articles?',
        'description' => 'This removes each selected article from blog listings and feeds, and its address returns a 404. You can restore them from the deleted records filter.',
    ],
    'duplicate' => [
        'label' => 'Copy',
        'heading' => 'Copy this article?',
        'description' => 'The copy is a draft with its own name, address and text. It shares the layout of the article and saved sections.',
        'submit' => 'Copy',
        'done' => 'Copy saved as a draft: :name',
    ],
    'delete_modal' => [
        'heading' => 'Delete this article?',
        'description' => 'This removes the article from blog listings and feeds, and its address returns a 404. You can restore it from the deleted records filter.',
    ],
    'force_delete_bulk_modal' => [
        'heading' => 'Permanently delete these articles?',
        'description' => 'This permanently removes each selected article and its uploaded media. Their addresses return a 404. This cannot be undone.',
    ],
];
