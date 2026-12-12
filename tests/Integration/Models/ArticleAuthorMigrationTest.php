<?php

declare(strict_types=1);

use Capell\Blog\Actions\DuplicateArticleAction;
use Capell\Blog\Models\Article;
use Capell\Core\Support\TableName;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('backfills author_id from created_by for articles that existed before the column', function (): void {
    $creator = User::factory()->create();
    $article = Article::factory()->state(['created_by' => $creator->getKey()])->create();

    $migration = require __DIR__ . '/../../../database/migrations/2026_12_09_000001_add_author_id_to_articles_table.php';
    $migration->down();

    expect(Schema::hasColumn(TableName::resolve('articles'), 'author_id'))->toBeFalse();

    $migration->up();

    $authorId = DB::table(TableName::resolve('articles'))->where('id', $article->getKey())->value('author_id');

    expect(is_numeric($authorId) ? (int) $authorId : null)->toBe((int) $creator->getKey());
});

it('fills only missing authors when it runs again on a table that already has the column', function (): void {
    $creator = User::factory()->create();
    $chosen = User::factory()->create();
    $missing = Article::factory()->state(['created_by' => $creator->getKey()])->create();
    $kept = Article::factory()->state(['created_by' => $creator->getKey()])->create();
    $missing->forceFill(['author_id' => null])->saveQuietly();
    $kept->forceFill(['author_id' => $chosen->getKey()])->saveQuietly();

    $migration = require __DIR__ . '/../../../database/migrations/2026_12_09_000001_add_author_id_to_articles_table.php';
    $migration->up();

    $authors = DB::table(TableName::resolve('articles'))->whereIn('id', [$missing->getKey(), $kept->getKey()])->pluck('author_id', 'id');

    expect(is_numeric($authors[$missing->getKey()] ?? null) ? (int) $authors[$missing->getKey()] : null)->toBe((int) $creator->getKey())
        ->and(is_numeric($authors[$kept->getKey()] ?? null) ? (int) $authors[$kept->getKey()] : null)->toBe((int) $chosen->getKey());
});

it('keeps the author when an article is duplicated', function (): void {
    $creator = User::factory()->create();
    $author = User::factory()->create();
    $article = Article::factory()->state(['created_by' => $creator->getKey()])->withTranslations()->create();
    $article->forceFill(['author_id' => $author->getKey()])->saveQuietly();

    $copy = DuplicateArticleAction::run($article);

    expect($copy->getAttribute('author_id'))->toBe($author->getKey());
});
