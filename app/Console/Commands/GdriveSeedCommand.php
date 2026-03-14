<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use App\Models\GdriveUpload;
use App\Models\MediaDownload;

class GdriveSeedCommand extends Command
{
    protected $signature = 'gdrive:seed
                            {--chunk-size=1000 : Number of records to process per chunk}
                            {--reset : Reset seeding progress and start fresh}';

    protected $description = 'Seed gdrive_uploads table with downloaded media files';

    private int $totalInserted = 0;
    private int $totalProcessed = 0;
    private int $totalMissing = 0;
    private int $totalSkipped = 0;
    private int $lastProcessedId = 0;

    public function handle()
    {
        $this->info('Starting Google Drive upload queue seeding...');

        DB::connection()->disableQueryLog();

        $chunkSize = (int) $this->option('chunk-size');
        $reset = $this->option('reset');
        $basePath = rtrim(config('backup.storage_path'), '/');

        // Get or reset checkpoint
        if ($reset) {
            $this->setCheckpoint(0);
            $this->info('Reset checkpoint to start from beginning');
        }

        $this->lastProcessedId = $this->getCheckpoint();

        if ($this->lastProcessedId > 0) {
            $this->info("Resuming from media_download ID: {$this->lastProcessedId}");
        }

        $startTime = microtime(true);

        // Count total and remaining
        $totalDownloaded = MediaDownload::where('is_downloaded', true)->count();
        $remaining = MediaDownload::where('is_downloaded', true)
            ->where('id', '>', $this->lastProcessedId)
            ->count();

        if ($totalDownloaded === 0) {
            $this->error('No downloaded media found. Please run backup:parallel first.');
            return Command::FAILURE;
        }

        if ($remaining === 0) {
            $this->info('All downloaded files are already processed!');
            return Command::SUCCESS;
        }

        $this->info("Total downloaded: {$totalDownloaded}, Remaining: {$remaining}");
        $this->info("Storage path: {$basePath}");

        // Show sample to verify path construction
        $sample = MediaDownload::where('is_downloaded', true)
            ->where('id', '>', $this->lastProcessedId)
            ->first();
        if ($sample) {
            $entity = $this->getEntity($sample->entity_type, $sample->entity_id);
            if ($entity) {
                $url = $entity->{$sample->field_name} ?? null;
                if ($url) {
                    $samplePath = $this->getLocalPath($url, $basePath);
                    $this->info("Sample path: {$samplePath}");
                    $this->info("File exists: " . (File::exists($samplePath) ? 'YES' : 'NO'));
                }
            }
        }

        $bar = $this->output->createProgressBar($remaining);
        $bar->setFormat('verbose');

        MediaDownload::where('is_downloaded', true)
            ->where('id', '>', $this->lastProcessedId)
            ->orderBy('id')
            ->chunk($chunkSize, function ($downloads) use ($bar, $basePath) {
                $inserts = [];

                foreach ($downloads as $download) {
                    // Get the entity
                    $entity = $this->getEntity($download->entity_type, $download->entity_id);

                    if (!$entity) {
                        $this->totalMissing++;
                        $bar->advance();
                        $this->lastProcessedId = $download->id;
                        continue;
                    }

                    $fieldName = $download->field_name;
                    $url = $entity->$fieldName ?? null;

                    if (empty($url)) {
                        $this->totalSkipped++;
                        $bar->advance();
                        $this->lastProcessedId = $download->id;
                        continue;
                    }

                    // Build local path
                    $localPath = $this->getLocalPath($url, $basePath);

                    if (!File::exists($localPath)) {
                        $this->totalMissing++;
                        $bar->advance();
                        $this->lastProcessedId = $download->id;
                        continue;
                    }

                    $fileSize = File::size($localPath);

                    $inserts[] = [
                        'media_download_id' => $download->id,
                        'local_path' => $localPath,
                        'original_size' => $fileSize,
                        'is_encrypted' => false,
                        'is_uploaded' => false,
                        'attempts' => 0,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];

                    $this->totalProcessed++;
                    $this->lastProcessedId = $download->id;
                    $bar->advance();
                }

                if (!empty($inserts)) {
                    $inserted = DB::table('gdrive_uploads')->insertOrIgnore($inserts);
                    $this->totalInserted += $inserted;
                }

                // Save checkpoint after each chunk
                $this->setCheckpoint($this->lastProcessedId);
            });

        $bar->finish();
        $this->newLine(2);

        $duration = round(microtime(true) - $startTime, 2);

        $this->info("Seeding completed in {$duration} seconds");
        $this->info("Total scanned: " . ($this->totalProcessed + $this->totalMissing + $this->totalSkipped));
        $this->info("Files found and inserted: {$this->totalInserted}");
        $this->info("Files missing on disk: {$this->totalMissing}");
        $this->info("Empty URLs skipped: {$this->totalSkipped}");
        $this->info("Last processed ID: {$this->lastProcessedId}");

        // Show inserted count from DB
        $dbCount = DB::table('gdrive_uploads')->count();
        $this->info("Total records in gdrive_uploads table: {$dbCount}");

        return Command::SUCCESS;
    }

    /**
     * Get checkpoint (last processed ID)
     */
    private function getCheckpoint(): int
    {
        $checkpointFile = storage_path('app/gdrive_seed_checkpoint.txt');

        if (File::exists($checkpointFile)) {
            return (int) File::get($checkpointFile);
        }

        return 0;
    }

    /**
     * Save checkpoint
     */
    private function setCheckpoint(int $id): void
    {
        $checkpointFile = storage_path('app/gdrive_seed_checkpoint.txt');
        File::put($checkpointFile, $id);
    }

    private function getEntity(string $entityType, int $entityId)
    {
        $table = $entityType === 'collection' ? 'collections' : 'stickers';
        return DB::table($table)->where('id', $entityId)->first();
    }

    private function getLocalPath(string $url, string $basePath): string
    {
        if (config('backup.mirror_structure', true)) {
            $parsedUrl = parse_url($url);
            $urlPath = $parsedUrl['path'] ?? '';
            $urlPath = ltrim($urlPath, '/');

            return "{$basePath}/{$urlPath}";
        }

        // Fallback for custom structure
        $filename = basename(parse_url($url, PHP_URL_PATH));
        return "{$basePath}/{$filename}";
    }
}