<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $table = TableName::resolve('articles');

        if (! Schema::hasTable($table)) {
            return;
        }

        if (! Schema::hasColumn($table, 'author_id')) {
            Schema::table($table, function (Blueprint $table): void {
                // No foreign key: hosts may point the author at their own users table.
                $table->unsignedBigInteger('author_id')->nullable()->index();
            });
        }

        // Existing articles keep showing the person who created them. Only
        // missing authors are filled, so a rerun never overwrites a chosen one.
        DB::table($table)->whereNull('author_id')->update(['author_id' => DB::raw('created_by')]);
    }

    public function down(): void
    {
        $table = TableName::resolve('articles');

        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'author_id')) {
            return;
        }

        Schema::table($table, function (Blueprint $table): void {
            $table->dropIndex(['author_id']);
            $table->dropColumn('author_id');
        });
    }
};
