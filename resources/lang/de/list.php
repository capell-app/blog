<?php

declare(strict_types=1);

return [
    'tiles' => [
        'drafts' => 'Entwürfe',
        'drafts_description' => 'Für Leser noch nicht sichtbar',
        'scheduled' => 'Geplant',
        'next_scheduled' => 'Nächste Veröffentlichung :date',
        'nothing_scheduled' => 'Nichts zur Veröffentlichung geplant',
        'published' => 'Veröffentlicht',
        'published_description' => 'Jetzt auf der Website sichtbar',
        'needs_attention' => 'Braucht Aufmerksamkeit',
        'needs_attention_description' => 'Ohne Beitragsbild, Auszug oder SEO-Beschreibung',
    ],
    'rhythm' => [
        'heading' => 'Veröffentlichungsrhythmus',
        'last_published' => '{0} Zuletzt heute veröffentlicht|{1} Zuletzt gestern veröffentlicht|[2,*] Zuletzt vor :days Tagen veröffentlicht',
        'never_published' => 'Noch nichts veröffentlicht',
        'aria' => ':total Artikel in den letzten 12 Monaten veröffentlicht',
        'bar' => ':month: :count veröffentlicht',
    ],
    'seo' => [
        'heading' => 'Artikel-SEO',
        'description' => 'So erscheinen Artikel in Suchergebnissen. Zählt nur Artikel.',
        'total' => 'Artikel',
        'missing_description' => 'Ohne Beschreibung',
        'missing_title' => 'Ohne SEO-Titel',
        'duplicate_titles' => 'Doppelte Titel',
    ],
    'columns' => [
        'featured_image' => 'Bild',
        'author' => 'Autor',
        'no_author' => 'Unbekannt',
        'published_at' => 'Veröffentlicht',
        'filter_by_tag' => 'Nur Artikel mit diesem Schlagwort anzeigen',
    ],
    'filters' => [
        'needs_attention' => 'Braucht Aufmerksamkeit',
    ],
    'bulk_tags' => [
        'label' => 'Schlagwörter hinzufügen oder entfernen',
        'heading' => 'Schlagwörter der ausgewählten Artikel ändern',
        'description' => 'Beim Hinzufügen bleiben die übrigen Schlagwörter erhalten. Beim Entfernen werden nur die gewählten Schlagwörter entfernt.',
        'submit' => 'Schlagwörter aktualisieren',
        'mode' => 'Änderung',
        'add' => 'Diese Schlagwörter hinzufügen',
        'remove' => 'Diese Schlagwörter entfernen',
        'done' => '{0} Keine Artikel geändert|{1} Schlagwörter bei 1 Artikel aktualisiert|[2,*] Schlagwörter bei :count Artikeln aktualisiert',
    ],
    'editor' => [
        'heading' => 'Artikel',
        'author_hint' => 'Wird als Autorenzeile und auf der Autorenseite angezeigt.',
        'checklist' => 'Bereit zur Veröffentlichung',
        'checklist_hint' => 'Optional. Sie können ohne diese Angaben veröffentlichen, aber Leser und Suchmaschinen sehen sie.',
        'length' => 'Länge',
        'length_value' => ':words · :minutes',
        'words' => ':count Wort|:count Wörter',
        'reading_time' => ':count Min. Lesezeit',
        'no_text' => 'Noch kein Text',
        'preview' => [
            'label' => 'Such- und Social-Vorschau',
            'hint' => 'So sieht der Artikel in einem Suchergebnis oder einem geteilten Link aus, abgeleitet aus SEO-Titel, SEO-Beschreibung und Beitragsbild.',
            'none' => 'Noch keine SEO-Beschreibung.',
            'title_cut' => 'Der Titel wird nach :count Zeichen abgeschnitten.',
            'description_cut' => 'Die Beschreibung wird nach :count Zeichen abgeschnitten.',
        ],
        'done' => 'erledigt',
        'missing' => 'fehlt',
        'items' => [
            'featured_image' => 'Beitragsbild',
            'excerpt' => 'Auszug',
            'seo_description' => 'SEO-Beschreibung',
        ],
    ],
];
