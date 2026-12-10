<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Every statement the AI introduces beyond the curator's own notes is
     * recorded here so it can be shown with its source and explicitly
     * approved or removed before the draft is allowed to publish.
     */
    public function up(): void
    {
        Schema::create('story_additions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('story_id')->constrained('stories')->onDelete('cascade');
            $table->text('claim');
            $table->string('source', 255);
            $table->string('url', 2048)->nullable();
            $table->string('kind', 16)->default('background');
            $table->string('status', 16)->default('pending')->index();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('story_additions');
    }
};
