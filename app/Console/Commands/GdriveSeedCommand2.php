<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use App\Models\GdriveUpload;
use App\Models\MediaDownload;

class GdriveSeedCommand2 extends Command
{
    protected $signature = 'gdrive:seed2
                            {--chunk-size=1000 : Number of records to process per chunk}';

    protected $description = 'Seed gdrive_uploads table with downloaded media files';

    private int $totalInserted = 0;
    private int $totalProcessed = 0;
    private int $totalMissing = 0;

    public function handle()
    {
        $this->info('Starting Google Drive upload queue seeding...');

        DB::connection()->disableQueryLog();

        $chunkSize = (int) $this->option('chunk-size');
        $basePath = rtrim(config('backup.storage_path'), '/');

        $startTime = microtime(true);

        // Count existing records
        $existingCount = DB::table('gdrive_uploads')->count();
        $this->info("Found {$existingCount} existing records in gdrive_uploads");

        // Count total downloaded and new records using LEFT JOIN (efficient!)
        $totalDownloaded = MediaDownload::where('is_downloaded', true)->count();

        $newRecordsCount = DB::table('media_downloads as md')
            ->leftJoin('gdrive_uploads as gu', 'md.id', '=', 'gu.media_download_id')
            ->where('md.is_downloaded', true)
            ->whereNull('gu.id')
            ->count();

        if ($totalDownloaded === 0) {
            $this->error('No downloaded media found. Please run backup:parallel first.');
            return Command::FAILURE;
        }

        if ($newRecordsCount === 0) {
            $this->info('No new downloaded files to seed. All files are already in the queue.');
            return Command::SUCCESS;
        }

        $this->info("Found {$newRecordsCount} new downloaded files to add (out of {$totalDownloaded} total)");
        $bar = $this->output->createProgressBar($newRecordsCount);
        $bar->setFormat('verbose');

        // Use LEFT JOIN to get only records not in gdrive_uploads
        DB::table('media_downloads as md')
            ->select('md.*')
            ->leftJoin('gdrive_uploads as gu', 'md.id', '=', 'gu.media_download_id')
            ->where('md.is_downloaded', true)
            ->whereNull('gu.id')
            ->orderBy('md.id')
            ->chunk($chunkSize, function ($downloads) use ($bar, $basePath) {
                $inserts = [];

                foreach ($downloads as $download) {
                    // Get the entity
                    $entity = $this->getEntity($download->entity_type, $download->entity_id);

                    if (!$entity) {
                        $this->totalMissing++;
                        $bar->advance();
                        continue;
                    }

                    $fieldName = $download->field_name;
                    $url = $entity->$fieldName ?? null;

                    if (empty($url)) {
                        $this->totalMissing++;
                        $bar->advance();
                        continue;
                    }

                    // Build local path
                    $localPath = $this->getLocalPath($url, $basePath);

                    if (!File::exists($localPath)) {
                        $this->totalMissing++;
                        $bar->advance();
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
                    $bar->advance();
                }

                if (!empty($inserts)) {
                    // Use insertOrIgnore for safety
                    $inserted = DB::table('gdrive_uploads')->insertOrIgnore($inserts);
                    $this->totalInserted += $inserted;
                }
            });

        $bar->finish();
        $this->newLine(2);

        $duration = round(microtime(true) - $startTime, 2);

        $this->info("Seeding completed in {$duration} seconds");
        $this->info("Total records processed: {$this->totalProcessed}");
        $this->info("Total records inserted: {$this->totalInserted}");
        $this->info("Total missing files: {$this->totalMissing}");

        return Command::SUCCESS;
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