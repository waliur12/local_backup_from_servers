<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use App\Models\GdriveUpload;
use App\Services\EncryptionService;
use App\Services\GoogleDriveService;

class GdriveUploadCommand extends Command
{
    protected $signature = 'gdrive:upload
                            {--limit= : Limit number of files to process (applies separately to encrypt and upload)}
                            {--skip-encryption : Skip encryption (upload raw files)}
                            {--cleanup : Delete encrypted files after successful upload}
                            {--encrypt-only : Only encrypt files, skip upload}
                            {--upload-only : Only upload already encrypted files, skip encryption}';

    protected $description = 'Encrypt and upload local media files to Google Drive';

    private int $encryptedCount = 0;
    private int $uploadedCount = 0;
    private int $failedCount = 0;
    private int $skippedCount = 0;
    private array $uploadedInThisRun = []; // Track what we uploaded

    private EncryptionService $encryptionService;
    private GoogleDriveService $driveService;

    public function handle()
    {
        $this->info('Starting Google Drive upload process...');

        DB::connection()->disableQueryLog();

        $limit = $this->option('limit');
        $skipEncryption = $this->option('skip-encryption');
        $cleanup = $this->option('cleanup');

        $batchSize = config('backup.batch_size', 100);
        $maxAttempts = config('backup.max_attempts', 3);

        try {
            if (!$skipEncryption) {
                $this->encryptionService = new EncryptionService();
            }
            $this->driveService = new GoogleDriveService();
        } catch (\Exception $e) {
            $this->error("Initialization failed: " . $e->getMessage());
            return Command::FAILURE;
        }

        $startTime = microtime(true);
        $processedTotal = 0;

        // Step 1: Encrypt files if needed
        if (!$skipEncryption) {
            $this->info('Step 1: Encrypting files...');
            $encryptedInThisRun = $this->encryptFiles($batchSize, $maxAttempts, $limit, $processedTotal);
            $this->newLine();

            if ($encryptedInThisRun > 0) {
                $this->info("✅ Encrypted {$encryptedInThisRun} files in this run");
            }
        } else {
            $this->info('Skipping encryption as requested');
        }

        // Step 2: Upload files to Google Drive
        $this->info('Step 2: Uploading to Google Drive...');

        // Reset processed count for upload phase
        $uploadProcessedTotal = 0;
        $this->uploadFiles($batchSize, $maxAttempts, $limit, $uploadProcessedTotal, $skipEncryption);

        // Step 3: Cleanup if requested
        if ($cleanup && !$skipEncryption) {
            $this->newLine();
            $this->info('Step 3: Cleaning up encrypted files...');
            $this->cleanupEncryptedFiles();
        }

        $duration = round(microtime(true) - $startTime, 2);

        $this->newLine(2);
        $this->info("Upload process completed in {$duration} seconds");
        $this->info("Files encrypted: {$this->encryptedCount}");
        $this->info("Files uploaded: {$this->uploadedCount}");
        $this->info("Failed: {$this->failedCount}");
        $this->info("Skipped: {$this->skippedCount}");

        return Command::SUCCESS;
    }

    private function encryptFiles(int $batchSize, int $maxAttempts, ?int $limit, int &$processedTotal): int
    {
        $query = GdriveUpload::needsEncryption()
            ->where('attempts', '<', $maxAttempts);

        if ($limit) {
            $remaining = $limit - $processedTotal;
            if ($remaining <= 0) return 0;
            $query->limit($remaining);
        }

        $totalToEncrypt = $query->count();

        if ($totalToEncrypt === 0) {
            $this->info('No files need encryption');
            return 0;
        }

        $this->info("Found {$totalToEncrypt} files to encrypt");
        $bar = $this->output->createProgressBar($totalToEncrypt);
        $bar->setFormat('verbose');

        $encryptedInThisRun = 0;

        $query->orderBy('id')
            ->chunk($batchSize, function ($uploads) use ($bar, &$processedTotal, &$encryptedInThisRun, $limit) {
                foreach ($uploads as $upload) {
                    if ($this->encryptFile($upload)) {
                        $encryptedInThisRun++;
                    }
                    $bar->advance();
                    $processedTotal++;

                    if ($limit && $processedTotal >= $limit) {
                        return false;
                    }
                }
            });

        $bar->finish();
        $this->newLine();

        return $encryptedInThisRun;
    }

    private function encryptFile(GdriveUpload $upload): bool
    {
        try {
            // Acquire lock to prevent duplicate encryption
            $lockName = "gdrive_encrypt_{$upload->id}";
            $hasLock = DB::selectOne("SELECT GET_LOCK(?, 0) as lock_result", [$lockName])->lock_result;

            if (!$hasLock) {
                // Another worker is handling this file
                $this->skippedCount++;
                return false;
            }

            // Double-check it wasn't encrypted while we waited
            $upload->refresh();
            if ($upload->is_encrypted) {
                DB::selectOne("SELECT RELEASE_LOCK(?) as release_result", [$lockName]);
                $this->skippedCount++;
                return false;
            }

            if (!File::exists($upload->local_path)) {
                $this->skippedCount++;
                $upload->recordFailure('Local file not found');
                DB::selectOne("SELECT RELEASE_LOCK(?) as release_result", [$lockName]);
                return false;
            }

            // Create encrypted path
            $encryptedDir = storage_path('app/encrypted');
            if (!File::exists($encryptedDir)) {
                File::makeDirectory($encryptedDir, 0755, true);
            }

            $encryptedPath = $encryptedDir . '/' . md5($upload->local_path . '_' . $upload->id) . '.enc';

            // Encrypt file
            $iv = $this->encryptionService->encryptFile($upload->local_path, $encryptedPath);
            $encryptedSize = File::size($encryptedPath);

            // Update record
            $upload->markAsEncrypted($encryptedPath, $iv, $encryptedSize);
            $this->encryptedCount++;

            // Release lock
            DB::selectOne("SELECT RELEASE_LOCK(?) as release_result", [$lockName]);

            return true;
        } catch (\Exception $e) {
            $this->failedCount++;
            $upload->recordFailure('Encryption failed: ' . $e->getMessage());
            Log::error("Encryption failed for {$upload->local_path}", ['error' => $e->getMessage()]);

            // Release lock on error
            if (isset($lockName)) {
                DB::selectOne("SELECT RELEASE_LOCK(?) as release_result", [$lockName]);
            }

            return false;
        }
    }

    private function uploadFiles(int $batchSize, int $maxAttempts, ?int $limit, int &$processedTotal, bool $skipEncryption): void
    {
        if ($skipEncryption) {
            // Upload original files
            $query = GdriveUpload::pending()
                ->where('attempts', '<', $maxAttempts);
        } else {
            // Upload encrypted files
            $query = GdriveUpload::readyForUpload()
                ->where('attempts', '<', $maxAttempts);
        }

        if ($limit) {
            $remaining = $limit - $processedTotal;
            if ($remaining <= 0) return;
            $query->limit($remaining);
        }

        $totalToUpload = $query->count();

        if ($totalToUpload === 0) {
            $this->info('No files ready for upload');
            $this->newLine();

            // Debug: Show current state
            $pending = GdriveUpload::pending()->count();
            $encrypted = GdriveUpload::where('is_encrypted', true)->count();
            $uploaded = GdriveUpload::where('is_uploaded', true)->count();

            $this->info("Debug info:");
            $this->info("  - Total pending: {$pending}");
            $this->info("  - Total encrypted: {$encrypted}");
            $this->info("  - Total uploaded: {$uploaded}");
            $this->info("  - Ready for upload (encrypted & not uploaded): {$totalToUpload}");

            return;
        }

        $this->info("Found {$totalToUpload} files to upload");
        $bar = $this->output->createProgressBar($totalToUpload);
        $bar->setFormat('verbose');

        $query->orderBy('id')
            ->chunk($batchSize, function ($uploads) use ($bar, &$processedTotal, $limit, $skipEncryption) {
                foreach ($uploads as $upload) {
                    $this->uploadFile($upload, $skipEncryption);
                    $bar->advance();
                    $processedTotal++;

                    if ($limit && $processedTotal >= $limit) {
                        return false;
                    }
                }
            });

        $bar->finish();
        $this->newLine();
    }

    private function uploadFile(GdriveUpload $upload, bool $skipEncryption): void
    {
        try {
            // Check if already uploaded (by any worker)
            $upload->refresh();
            if ($upload->is_uploaded) {
                $this->skippedCount++;
                return;
            }

            // Determine which file to upload
            if ($skipEncryption) {
                $fileToUpload = $upload->local_path;
            } else {
                $fileToUpload = $upload->encrypted_path;
            }

            if (!File::exists($fileToUpload)) {
                $this->skippedCount++;
                $upload->recordFailure('File to upload not found');
                return;
            }

            // Build Google Drive path (mirror local structure)
            $basePath = rtrim(config('backup.storage_path'), '/');
            $relativePath = str_replace($basePath . '/', '', $upload->local_path);

            if (!$skipEncryption) {
                // Add .enc extension
                $relativePath .= '.enc';
            }

            // Upload to Google Drive
            $fileSize = File::size($fileToUpload);

            if ($fileSize > 5 * 1024 * 1024) {
                // Use chunked upload for files > 5MB
                $result = $this->driveService->uploadLargeFile($fileToUpload, $relativePath);
            } else {
                $result = $this->driveService->uploadFile($fileToUpload, $relativePath);
            }

            // If file was skipped (already exists in Google Drive), still mark as uploaded
            if ($result['action'] === 'skipped') {
                $this->skippedCount++;
            }

            // Update record
            $upload->markAsUploaded($result['id'], $relativePath);
            $this->uploadedCount++;

            // Track this upload for cleanup
            $this->uploadedInThisRun[] = $upload->id;
        } catch (\Exception $e) {
            $this->failedCount++;
            $upload->recordFailure('Upload failed: ' . $e->getMessage());
            Log::error("Upload failed for {$upload->local_path}", ['error' => $e->getMessage()]);
        }
    }

    /**
     * Cleanup only files that were uploaded in this run
     */
    private function cleanupUploadedInThisRun(): int
    {
        if (empty($this->uploadedInThisRun)) {
            return 0;
        }

        $uploads = GdriveUpload::whereIn('id', $this->uploadedInThisRun)
            ->where('is_uploaded', true)
            ->where('is_encrypted', true)
            ->whereNotNull('encrypted_path')
            ->get();

        $deleted = 0;
        foreach ($uploads as $upload) {
            if (File::exists($upload->encrypted_path)) {
                try {
                    File::delete($upload->encrypted_path);
                    $deleted++;
                } catch (\Exception $e) {
                    Log::warning("Failed to delete encrypted file: {$upload->encrypted_path}");
                }
            }
        }

        return $deleted;
    }

    /**
     * Cleanup all uploaded encrypted files (final cleanup)
     */
    private function cleanupAllUploadedFiles(): int
    {
        $uploads = GdriveUpload::where('is_uploaded', true)
            ->where('is_encrypted', true)
            ->whereNotNull('encrypted_path')
            ->get();

        $deleted = 0;
        foreach ($uploads as $upload) {
            if (File::exists($upload->encrypted_path)) {
                try {
                    File::delete($upload->encrypted_path);
                    $deleted++;
                } catch (\Exception $e) {
                    Log::warning("Failed to delete encrypted file: {$upload->encrypted_path}");
                }
            }
        }

        return $deleted;
    }

    private function cleanupEncryptedFiles(): int
    {
        $uploaded = GdriveUpload::where('is_uploaded', true)
            ->where('is_encrypted', true)
            ->whereNotNull('encrypted_path')
            ->get();

        $deleted = 0;
        foreach ($uploaded as $upload) {
            if (File::exists($upload->encrypted_path)) {
                File::delete($upload->encrypted_path);
                $deleted++;
            }
        }

        if ($deleted > 0) {
            $this->info("Deleted {$deleted} encrypted files");
        }

        return $deleted;
    }
}
