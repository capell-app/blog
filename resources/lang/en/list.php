<?php

declare(strict_types=1);

return [
    'tiles' => [
        'drafts' => 'Drafts',
        'drafts_description' => 'Not visible to readers yet',
        'scheduled' => 'Scheduled',
        'next_scheduled' => 'Next goes live :date',
        'nothing_scheduled' => 'Nothing queued to go live',
        'published' => 'Published',
        'published_description' => 'Live on the site now',
        'needs_attention' => 'Needs attention',
        'needs_attention_description' => 'Missing a featured image, excerpt or SEO description',
    ],
    'rhythm' => [
        'heading' => 'Posting rhythm',
        'last_published' => '{0} Last published today|{1} Last published yesterday|[2,*] Last published :days days ago',
        'never_published' => 'Nothing published yet',
        'aria' => ':total articles published in the last 12 months',
        'bar' => ':month: :count published',
    ],
    'seo' => [
        'heading' => 'Article SEO',
        'description' => 'How articles appear in search results. Counts articles only.',
        'total' => 'Articles',
        'missing_description' => 'Missing description',
        'missing_title' => 'Missing SEO title',
        'duplicate_titles' => 'Duplicate titles',
    ],
    'columns' => [
        'featured_image' => 'Image',
        'author' => 'Author',
        'no_author' => 'Unknown',
        'published_at' => 'Published',
        'filter_by_tag' => 'Show only articles with this tag',
    ],
    'filters' => [
        'needs_attention' => 'Needs attention',
    ],
    'bulk_tags' => [
        'label' => 'Add or remove tags',
        'heading' => 'Change tags on the selected articles',
        'description' => 'Adding keeps each article\'s other tags. Removing only takes away the tags you choose.',
        'submit' => 'Update tags',
        'mode' => 'Change',
        'add' => 'Add these tags',
        'remove' => 'Remove these tags',
        'done' => '{0} No articles changed|{1} Tags updated on 1 article|[2,*] Tags updated on :count articles',
    ],
    'editor' => [
        'heading' => 'Article',
        'author_hint' => 'Shown as the byline and on the author page.',
        'checklist' => 'Ready to publish',
        'checklist_hint' => 'Optional. You can publish without these, but readers and search engines see them.',
        'length' => 'Length',
        'length_value' => ':words · :minutes',
        'words' => ':count word|:count words',
        'reading_time' => ':count min read',
        'no_text' => 'No text yet',
        'preview' => [
            'label' => 'Search and social preview',
            'hint' => 'How the article looks in a search result or a shared link, from its SEO title, SEO description and featured image.',
            'none' => 'No SEO description yet.',
            'title_cut' => 'The title is cut after :count characters.',
            'description_cut' => 'The description is cut after :count characters.',
        ],
        'done' => 'done',
        'missing' => 'missing',
        'items' => [
            'featured_image' => 'Featured image',
            'excerpt' => 'Excerpt',
            'seo_description' => 'SEO description',
        ],
    ],
];
