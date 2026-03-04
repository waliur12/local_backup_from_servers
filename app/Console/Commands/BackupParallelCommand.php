<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\Client\Pool;
use Illuminate\Support\Facades\Http;
use App\Models\MediaDownload;

class BackupParallelCommand extends Command
{
    protected $signature = 'backup:parallel
                            {--workers=10 : Number of concurrent download workers}
                            {--limit= : Limit number of downloads in this run}
                            {--entity= : Download only specific entity type (collection|sticker)}
                            {--retry-failed : Retry previously failed downloads}';

    protected $description = 'Download media assets using parallel/concurrent requests (MUCH FASTER)';

    private int $successCount = 0;
    private int $failureCount = 0;
    private int $skippedCount = 0;
    private array $activeLocks = [];

    public function handle()
    {
        $this->info('Starting PARALLEL media backup...');

        // Disable query logging for performance
        DB::connection()->disableQueryLog();

        $workers = (int) $this->option('workers');
        $limit = $this->option('limit');
        $entityFilter = $this->option('entity');
        $retryFailed = $this->option('retry-failed');

        $batchSize = config('backup.batch_size', 100);
        $maxAttempts = config('backup.max_attempts', 3);

        // Ensure storage directory exists
        $this->ensureStorageExists();

        // Register shutdown handler to release locks on exit
        register_shutdown_function(function () {
            $this->releaseAllLocks();
        });

        $startTime = microtime(true);
        $processedTotal = 0;

        // Build query for pending downloads
        $query = MediaDownload::query()
            ->where(function ($q) use ($maxAttempts, $retryFailed) {
                if ($retryFailed) {
                    $q->where('is_downloaded', false);
                } else {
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
        $this->info("Using {$workers} concurrent workers");
        $bar = $this->output->createProgressBar($totalPending);
        $bar->setFormat('verbose');

        // Process in batches with parallel downloads
        $query->orderBy('id')
            ->chunk($batchSize, function ($downloads) use ($bar, &$processedTotal, $limit, $workers) {
                $this->processParallelBatch($downloads, $workers, $bar);
                $processedTotal += $downloads->count();

                // Check limit
                if ($limit && $processedTotal >= $limit) {
                    return false; // Stop chunking
                }
            });

        $bar->finish();
        $this->newLine(2);

        $duration = round(microtime(true) - $startTime, 2);
        $rate = $duration > 0 ? round($this->successCount / $duration, 2) : 0;

        $this->info("Backup completed in {$duration} seconds");
        $this->info("Download rate: {$rate} files/second");
        $this->info("Successful: {$this->successCount}");
        $this->info("Failed: {$this->failureCount}");
        $this->info("Skipped: {$this->skippedCount}");

        // Clean up any remaining locks
        $this->releaseAllLocks();

        return Command::SUCCESS;
    }

    private function processParallelBatch($downloads, int $workers, $bar): void
    {
        // Prepare download jobs
        $jobs = [];
        $downloadMap = [];

        foreach ($downloads as $download) {
            // Skip if already being processed or completed
            if ($this->isLocked($download->id) || $download->is_downloaded) {
                $bar->advance();
                continue;
            }

            $entity = $this->getEntity($download->entity_type, $download->entity_id);

            if (!$entity) {
                $this->skippedCount++;
                $download->recordFailure('Entity not found');
                $bar->advance();
                continue;
            }

            $fieldName = $download->field_name;
            $url = $entity->$fieldName ?? null;

            if (empty($url)) {
                $this->skippedCount++;
                $download->recordFailure('Empty URL');
                $bar->advance();
                continue;
            }

            $fullUrl = $this->buildFullUrl($url);
            $localPath = $this->getLocalPath($url, $download->entity_type, $download->entity_id, $fieldName);

            // Check if file already exists
            if (File::exists($localPath)) {
                $fileSize = File::size($localPath);
                $download->markAsDownloaded($fileSize);
                $this->successCount++;
                $bar->advance();
                continue;
            }

            // Lock this download to prevent duplicates
            if ($this->acquireLock($download->id)) {
                // Add to parallel job queue
                $jobs[] = [
                    'url' => $fullUrl,
                    'path' => $localPath,
                    'download' => $download,
                ];
            } else {
                // Another process is handling this
                $bar->advance();
                continue;
            }

            // Limit concurrent requests per batch
            if (count($jobs) >= $workers) {
                $this->executeParallelDownloads($jobs, $bar);
                // Release locks for completed jobs
                foreach ($jobs as $job) {
                    $this->releaseLock($job['download']->id);
                }
                $jobs = [];
            }
        }

        // Process remaining jobs
        if (!empty($jobs)) {
            $this->executeParallelDownloads($jobs, $bar);
            // Release locks for completed jobs
            foreach ($jobs as $job) {
                $this->releaseLock($job['download']->id);
            }
        }
    }

    private function executeParallelDownloads(array $jobs, $bar): void
    {
        $timeout = config('backup.timeout', 60);

        // Execute all downloads in parallel using HTTP Pool
        $responses = Http::pool(function (Pool $pool) use ($jobs, $timeout) {
            $requests = [];
            foreach ($jobs as $job) {
                $requests[] = $pool->timeout($timeout)->get($job['url']);
            }
            return $requests;
        });

        // Process responses
        foreach ($jobs as $index => $job) {
            $response = $responses[$index];
            $download = $job['download'];
            $localPath = $job['path'];

            try {
                // Check if response is an exception
                if ($response instanceof \Exception) {
                    throw $response;
                }

                // Check if response is successful
                if ($response->successful()) {
                    // Ensure directory exists
                    $directory = dirname($localPath);
                    if (!File::exists($directory)) {
                        File::makeDirectory($directory, 0755, true);
                    }

                    // Save file
                    File::put($localPath, $response->body());
                    $fileSize = File::size($localPath);

                    $download->markAsDownloaded($fileSize);
                    $this->successCount++;
                } else {
                    $this->failureCount++;
                    $download->recordFailure("HTTP {$response->status()}");
                }
            } catch (\Illuminate\Http\Client\ConnectionException $e) {
                $this->failureCount++;
                $download->recordFailure("Connection failed: " . $e->getMessage());
                Log::error("Connection error: {$job['url']}", ['error' => $e->getMessage()]);
            } catch (\Illuminate\Http\Client\RequestException $e) {
                $this->failureCount++;
                $download->recordFailure("Request failed: " . $e->getMessage());
                Log::error("Request error: {$job['url']}", ['error' => $e->getMessage()]);
            } catch (\Exception $e) {
                $this->failureCount++;
                $download->recordFailure($e->getMessage());
                Log::error("Parallel download failed: {$job['url']}", ['error' => $e->getMessage()]);
            }

            $bar->advance();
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

        if (config('backup.mirror_structure', true)) {
            $parsedUrl = parse_url($url);
            $urlPath = $parsedUrl['path'] ?? '';
            $urlPath = ltrim($urlPath, '/');

            return "{$basePath}/{$urlPath}";
        }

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

    private function ensureStorageExists(): void
    {
        $storagePath = config('backup.storage_path');

        if (!File::exists($storagePath)) {
            File::makeDirectory($storagePath, 0755, true);
            $this->info("Created storage directory: {$storagePath}");
        }
    }

    /**
     * Acquire a lock for a download to prevent duplicates
     */
    private function acquireLock(int $downloadId): bool
    {
        try {
            // Use MySQL GET_LOCK for distributed locking
            $lockName = "backup_download_{$downloadId}";
            $timeout = 0; // Don't wait, return immediately

            $result = DB::selectOne("SELECT GET_LOCK(?, ?) as lock_result", [$lockName, $timeout]);

            if ($result->lock_result == 1) {
                // Track this lock so we can release it later
                $this->activeLocks[] = $downloadId;
                return true;
            }

            return false;
        } catch (\Exception $e) {
            Log::warning("Failed to acquire lock for download {$downloadId}: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Release a lock after download completes
     */
    private function releaseLock(int $downloadId): void
    {
        try {
            $lockName = "backup_download_{$downloadId}";
            DB::selectOne("SELECT RELEASE_LOCK(?) as release_result", [$lockName]);

            // Remove from active locks
            $this->activeLocks = array_filter($this->activeLocks, fn($id) => $id !== $downloadId);
        } catch (\Exception $e) {
            Log::warning("Failed to release lock for download {$downloadId}: " . $e->getMessage());
        }
    }

    /**
     * Release all locks held by this process
     */
    private function releaseAllLocks(): void
    {
        foreach ($this->activeLocks as $downloadId) {
            $this->releaseLock($downloadId);
        }
        $this->activeLocks = [];
    }

    /**
     * Check if a download is currently locked
     */
    private function isLocked(int $downloadId): bool
    {
        try {
            $lockName = "backup_download_{$downloadId}";
            $result = DB::selectOne("SELECT IS_USED_LOCK(?) as is_locked", [$lockName]);

            return $result->is_locked !== null;
        } catch (\Exception $e) {
            return false;
        }
    }
}
