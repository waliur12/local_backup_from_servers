<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use App\Models\MediaDownload;

class BackupRunCommand extends Command
{
    protected $signature = 'backup:run
                            {--limit= : Limit number of downloads in this run}
                            {--entity= : Download only specific entity type (collection|sticker)}
                            {--retry-failed : Retry previously failed downloads}';

    protected $description = 'Download pending media assets to local storage';

    private int $successCount = 0;
    private int $failureCount = 0;
    private int $skippedCount = 0;

    public function handle()
    {
        $this->info('Starting media backup...');

        // Disable query logging for performance
        DB::connection()->disableQueryLog();

        $limit = $this->option('limit');
        $entityFilter = $this->option('entity');
        $retryFailed = $this->option('retry-failed');

        $batchSize = config('backup.batch_size', 100);
        $maxAttempts = config('backup.max_attempts', 3);

        // Ensure storage directory exists
        $this->ensureStorageExists();

        $startTime = microtime(true);
        $processedTotal = 0;

        // Build query for pending downloads
        $query = MediaDownload::query()
            ->where(function ($q) use ($maxAttempts, $retryFailed) {
                if ($retryFailed) {
                    // Include failed items if retry flag is set
                    $q->where('is_downloaded', false);
                } else {
                    // Only get items that haven't exceeded max attempts
                    $q->where('is_downloaded', false)
                      ->where('attempts', '<', $maxAttempts);
                }
            });

        if ($entityFilter) {
            $query->where('entity_type', $entityFilter);
        }

        if ($limit) {
            $query->limit((int) $limit);
        }

        $totalPending = $query->count();

        if ($totalPending === 0) {
            $this->info('No pending downloads found.');
            return Command::SUCCESS;
        }

        $this->info("Found {$totalPending} pending downloads");
        $bar = $this->output->createProgressBar($totalPending);
        $bar->setFormat('verbose');

        // Process in batches
        $query->orderBy('id')
            ->chunk($batchSize, function ($downloads) use ($bar, &$processedTotal, $limit) {
                foreach ($downloads as $download) {
                    $this->processDownload($download);
                    $bar->advance();
                    $processedTotal++;

                    // Check limit
                    if ($limit && $processedTotal >= $limit) {
                        return false; // Stop chunking
                    }
                }
            });

        $bar->finish();
        $this->newLine(2);

        $duration = round(microtime(true) - $startTime, 2);

        $this->info("Backup completed in {$duration} seconds");
        $this->info("Successful: {$this->successCount}");
        $this->info("Failed: {$this->failureCount}");
        $this->info("Skipped: {$this->skippedCount}");

        return Command::SUCCESS;
    }

    private function processDownload(MediaDownload $download): void
    {
        try {
            // Get the entity and field value
            $entity = $this->getEntity($download->entity_type, $download->entity_id);

            if (!$entity) {
                $this->skippedCount++;
                $download->recordFailure('Entity not found');
                return;
            }

            $fieldName = $download->field_name;
            $url = $entity->$fieldName ?? null;

            if (empty($url)) {
                $this->skippedCount++;
                $download->recordFailure('Empty URL');
                return;
            }

            // Build full URL
            $fullUrl = $this->buildFullUrl($url);

            // Determine local file path
            $localPath = $this->getLocalPath($url, $download->entity_type, $download->entity_id, $fieldName);

            // Check if file already exists
            if (File::exists($localPath)) {
                $fileSize = File::size($localPath);
                $download->markAsDownloaded($fileSize);
                $this->successCount++;
                return;
            }

            // Download the file
            $this->downloadFile($fullUrl, $localPath, $download);

        } catch (\Exception $e) {
            $this->failureCount++;
            $download->recordFailure($e->getMessage());
            Log::error("Backup failed for {$download->entity_type}:{$download->entity_id}:{$download->field_name}", [
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function getEntity(string $entityType, int $entityId)
    {
        $table = $entityType === 'collection' ? 'collections' : 'stickers';
        return DB::table($table)->where('id', $entityId)->first();
    }

    private function buildFullUrl(string $path): string
    {
        $baseUrl = rtrim(config('backup.base_url'), '/');
        $path = ltrim($path, '/');

        return "{$baseUrl}/{$path}";
    }

    private function getLocalPath(string $url, string $entityType, int $entityId, string $fieldName): string
    {
        $basePath = rtrim(config('backup.storage_path'), '/');

        // Option 1: Mirror server structure exactly (default)
        if (config('backup.mirror_structure', true)) {
            // Parse the URL path (everything after domain)
            $parsedUrl = parse_url($url);
            $urlPath = $parsedUrl['path'] ?? '';

            // Remove leading slash and use the full path
            $urlPath = ltrim($urlPath, '/');

            return "{$basePath}/{$urlPath}";
        }

        // Option 2: Custom structure with sharding
        $filename = basename(parse_url($url, PHP_URL_PATH));

        if (config('backup.enable_sharding', false)) {
            $hash = md5("{$entityType}:{$entityId}:{$fieldName}");
            $depth = config('backup.sharding_depth', 2);
            $shards = [];

            for ($i = 0; $i < $depth; $i++) {
                $shards[] = substr($hash, $i * 2, 2);
            }

            $subPath = implode('/', $shards);
            $directory = "{$basePath}/{$entityType}/{$subPath}";
        } else {
            $directory = "{$basePath}/{$entityType}/{$entityId}";
        }

        return "{$directory}/{$filename}";
    }

    private function downloadFile(string $url, string $localPath, MediaDownload $download): void
    {
        $timeout = config('backup.timeout', 60);
        $retryDelay = config('backup.retry_delay', 1000);

        // Ensure directory exists
        $directory = dirname($localPath);
        if (!File::exists($directory)) {
            File::makeDirectory($directory, 0755, true);
        }

        // Download with retry logic
        $response = Http::timeout($timeout)
            ->retry(3, $retryDelay, function ($exception, $request) {
                return $exception instanceof \Illuminate\Http\Client\RequestException;
            })
            ->get($url);

        if ($response->successful()) {
            File::put($localPath, $response->body());
            $fileSize = File::size($localPath);

            $download->markAsDownloaded($fileSize);
            $this->successCount++;

            Log::info("Downloaded: {$url} -> {$localPath} ({$fileSize} bytes)");
        } else {
            throw new \Exception("HTTP {$response->status()}: Failed to download {$url}");
        }
    }

    private function ensureStorageExists(): void
    {
        $storagePath = config('backup.storage_path');

        if (!File::exists($storagePath)) {
            File::makeDirectory($storagePath, 0755, true);
            $this->info("Created storage directory: {$storagePath}");
        }
    }
}
