<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Hand-written stories have no source URL, so the unique url column has to
     * allow nulls. SQLite and MySQL both treat nulls as distinct inside a unique
     * index, so unlimited notes-only stories can coexist.
     */
    public function up(): void
    {
        Schema::table('stories', function (Blueprint $table) {
            $table->string('url', 2048)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('stories', function (Blueprint $table) {
            $table->string('url', 2048)->nullable(false)->change();
        });
    }
};
