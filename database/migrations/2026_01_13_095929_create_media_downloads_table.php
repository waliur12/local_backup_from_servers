<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('media_downloads', function (Blueprint $table) {
            $table->id();
            $table->enum('entity_type', ['collection', 'sticker'])->index();
            $table->unsignedBigInteger('entity_id')->index();
            $table->string('field_name', 50);
            $table->boolean('is_downloaded')->default(false)->index();
            $table->timestamp('downloaded_at')->nullable();
            $table->unsignedBigInteger('file_size')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->string('last_error')->nullable();
            $table->timestamps();

            // Composite unique index to prevent duplicates
            $table->unique(['entity_type', 'entity_id', 'field_name'], 'unique_media_download');

            // Composite index for efficient querying of pending downloads
            $table->index(['is_downloaded', 'entity_type', 'attempts'], 'pending_downloads_idx');
        });

        // Set engine to InnoDB explicitly for better performance with large datasets
        DB::statement('ALTER TABLE media_downloads ENGINE = InnoDB');

        // Optimize for batch inserts
        DB::statement('ALTER TABLE media_downloads ROW_FORMAT = DYNAMIC');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('media_downloads');
    }
};
