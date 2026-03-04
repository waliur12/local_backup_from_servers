<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use App\Models\MediaDownload;

class BackupSeedCommand extends Command
{
    protected $signature = 'backup:seed
                            {--chunk-size=1000 : Number of records to process per chunk}
                            {--entity= : Seed only specific entity type (collection|sticker)}';

    protected $description = 'Seed media_downloads table with all media assets from collections and stickers';

    private int $totalInserted = 0;
    private int $totalProcessed = 0;

    public function handle()
    {
        $this->info('Starting media downloads seeding...');

        // Disable query logging to save memory
        DB::connection()->disableQueryLog();

        $chunkSize = (int) $this->option('chunk-size');
        $entityFilter = $this->option('entity');

        $startTime = microtime(true);

        // Seed collections
        if (!$entityFilter || $entityFilter === 'collection') {
            $this->info('Seeding collections...');
            $this->seedCollections($chunkSize);
        }

        // Seed stickers
        if (!$entityFilter || $entityFilter === 'sticker') {
            $this->info('Seeding stickers...');
            $this->seedStickers($chunkSize);
        }

        $duration = round(microtime(true) - $startTime, 2);

        $this->newLine();
        $this->info("Seeding completed in {$duration} seconds");
        $this->info("Total records processed: {$this->totalProcessed}");
        $this->info("Total records inserted: {$this->totalInserted}");

        return Command::SUCCESS;
    }

    private function seedCollections(int $chunkSize): void
    {
        $fields = config('backup.collection_fields', ['cover_sticker', 'cover_sticker_thumb']);
        $totalCollections = DB::table('collections')->count();

        $bar = $this->output->createProgressBar($totalCollections);
        $bar->setFormat('verbose');

        DB::table('collections')
            ->orderBy('id')
            ->chunk($chunkSize, function ($collections) use ($fields, $bar) {
                $inserts = [];

                foreach ($collections as $collection) {
                    foreach ($fields as $field) {
                        // Only add if the field has a value
                        if (!empty($collection->$field)) {
                            $inserts[] = [
                                'entity_type' => 'collection',
                                'entity_id' => $collection->id,
                                'field_name' => $field,
                                'is_downloaded' => false,
                                'attempts' => 0,
                                'created_at' => now(),
                                'updated_at' => now(),
                            ];
                            $this->totalProcessed++;
                        }
                    }
                    $bar->advance();
                }

                if (!empty($inserts)) {
                    // Use insertOrIgnore to skip duplicates
                    $inserted = DB::table('media_downloads')->insertOrIgnore($inserts);
                    $this->totalInserted += $inserted;
                }
            });

        $bar->finish();
        $this->newLine();
    }

    private function seedStickers(int $chunkSize): void
    {
        $fields = config('backup.sticker_fields', ['url', 'thumb_url', 'gif_url', 'webp_url']);
        $totalStickers = DB::table('stickers')->count();

        $bar = $this->output->createProgressBar($totalStickers);
        $bar->setFormat('verbose');

        DB::table('stickers')
            ->orderBy('id')
            ->chunk($chunkSize, function ($stickers) use ($fields, $bar) {
                $inserts = [];

                foreach ($stickers as $sticker) {
                    foreach ($fields as $field) {
                        // Only add if the field has a value
                        if (!empty($sticker->$field)) {
                            $inserts[] = [
                                'entity_type' => 'sticker',
                                'entity_id' => $sticker->id,
                                'field_name' => $field,
                                'is_downloaded' => false,
                                'attempts' => 0,
                                'created_at' => now(),
                                'updated_at' => now(),
                            ];
                            $this->totalProcessed++;
                        }
                    }
                    $bar->advance();
                }

                if (!empty($inserts)) {
                    // Use insertOrIgnore to skip duplicates
                    $inserted = DB::table('media_downloads')->insertOrIgnore($inserts);
                    $this->totalInserted += $inserted;
                }
            });

        $bar->finish();
        $this->newLine();
    }
}
