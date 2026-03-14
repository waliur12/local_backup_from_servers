<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('gdrive_uploads', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('media_download_id')->index();
            $table->string('local_path', 500);
            $table->string('encrypted_path', 500)->nullable();
            $table->string('gdrive_file_id')->nullable();
            $table->string('gdrive_path', 500)->nullable();
            $table->string('encryption_iv')->nullable();
            $table->unsignedBigInteger('original_size')->nullable();
            $table->unsignedBigInteger('encrypted_size')->nullable();
            $table->boolean('is_encrypted')->default(false);
            $table->boolean('is_uploaded')->default(false)->index();
            $table->timestamp('uploaded_at')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->string('last_error')->nullable();
            $table->timestamps();

            // Foreign key
            $table->foreign('media_download_id')
                  ->references('id')
                  ->on('media_downloads')
                  ->onDelete('cascade');

            // Composite index for efficient querying
            $table->index(['is_uploaded', 'is_encrypted', 'attempts'], 'pending_uploads_idx');
        });

        // Set engine to InnoDB
        DB::statement('ALTER TABLE gdrive_uploads ENGINE = InnoDB');
        DB::statement('ALTER TABLE gdrive_uploads ROW_FORMAT = DYNAMIC');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('gdrive_uploads');
    }
};
