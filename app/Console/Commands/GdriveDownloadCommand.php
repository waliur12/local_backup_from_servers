<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use App\Models\GdriveUpload;
use App\Services\EncryptionService;
use App\Services\GoogleDriveService;

class GdriveDownloadCommand extends Command
{
    protected $signature = 'gdrive:download
                            {--limit= : Limit number of downloads}
                            {--file-id= : Download specific Google Drive file ID}
                            {--media-id= : Download specific media_download_id}
                            {--skip-decryption : Skip decryption (download encrypted files only)}
                            {--output-path= : Override default download path from config}';

    protected $description = 'Download and decrypt files from Google Drive (preserves folder structure)';

    private int $downloadedCount = 0;
    private int $decryptedCount = 0;
    private int $failedCount = 0;
    private int $skippedCount = 0;

    private EncryptionService $encryptionService;
    private GoogleDriveService $driveService;
    private string $basePath;

    public function handle()
    {
        $this->info('Starting Google Drive download process...');

        DB::connection()->disableQueryLog();

        $limit = $this->option('limit') ? (int) $this->option('limit') : null;
        $fileId = $this->option('file-id');
        $mediaId = $this->option('media-id');
        $skipDecryption = $this->option('skip-decryption');

        // Use custom path or default from config
        $this->basePath = $this->option('output-path') ?: config('backup.download_path');

        $batchSize = config('backup.batch_size', 100);

        try {
            $this->driveService = new GoogleDriveService();
            if (!$skipDecryption) {
                $this->encryptionService = new EncryptionService();
            }
        } catch (\Exception $e) {
            $this->error("Initialization failed: " . $e->getMessage());
            return Command::FAILURE;
        }

        // Ensure base directory exists
        if (!File::exists($this->basePath)) {
            File::makeDirectory($this->basePath, 0755, true);
            $this->info("Created download directory: {$this->basePath}");
        }

        $this->info("Download path: {$this->basePath}");
        $this->info("Folder structure will be preserved from Google Drive");

        $startTime = microtime(true);

        // Handle specific file download
        if ($fileId) {
            $this->downloadSpecificFile($fileId, $skipDecryption);
        } elseif ($mediaId) {
            $this->downloadByMediaId($mediaId, $skipDecryption);
        } else {
            $this->downloadBatch($batchSize, $limit, $skipDecryption);
        }

        $duration = round(microtime(true) - $startTime, 2);

        $this->newLine(2);
        $this->info("Download process completed in {$duration} seconds");
        $this->info("Files downloaded: {$this->downloadedCount}");
        $this->info("Files decrypted: {$this->decryptedCount}");
        $this->info("Failed: {$this->failedCount}");
        $this->info("Skipped: {$this->skippedCount}");

        return Command::SUCCESS;
    }

    private function downloadBatch(int $batchSize, ?int $limit, bool $skipDecryption): void
    {
        $query = GdriveUpload::where('is_uploaded', true);

        if ($limit) {
            $query->limit($limit);
        }

        $total = $query->count();

        if ($total === 0) {
            $this->info('No uploaded files found to download');
            return;
        }

        $this->info("Found {$total} uploaded files to download");
        $bar = $this->output->createProgressBar($total);
        $bar->setFormat('verbose');

        $query->orderBy('id')
            ->chunk($batchSize, function ($uploads) use ($bar, $skipDecryption) {
                foreach ($uploads as $upload) {
                    $this->downloadAndDecryptFile($upload, $skipDecryption);
                    $bar->advance();
                }
            });

        $bar->finish();
        $this->newLine();
    }

    private function downloadSpecificFile(string $fileId, bool $skipDecryption): void
    {
        $upload = GdriveUpload::where('gdrive_file_id', $fileId)->first();

        if (!$upload) {
            $this->error("File with Google Drive ID '{$fileId}' not found in database");
            return;
        }

        $this->info("Downloading file: {$upload->gdrive_path}");
        $this->downloadAndDecryptFile($upload, $skipDecryption);
    }

    private function downloadByMediaId(int $mediaId, bool $skipDecryption): void
    {
        $upload = GdriveUpload::where('media_download_id', $mediaId)->first();

        if (!$upload) {
            $this->error("File with media_download_id '{$mediaId}' not found");
            return;
        }

        if (!$upload->is_uploaded) {
            $this->error("File has not been uploaded to Google Drive yet");
            return;
        }

        $this->info("Downloading file: {$upload->gdrive_path}");
        $this->downloadAndDecryptFile($upload, $skipDecryption);
    }

    private function downloadAndDecryptFile(GdriveUpload $upload, bool $skipDecryption): void
    {
        try {
            // Build local path preserving Google Drive structure
            // Google Drive path: category/thumb/image.jpg.enc
            // Local path: D:\Stickers\category\thumb\image.jpg

            $gdriveRelativePath = $upload->gdrive_path;

            if ($skipDecryption) {
                // Keep .enc extension
                $localPath = $this->basePath . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $gdriveRelativePath);
            } else {
                // Remove .enc extension for decrypted file
                $gdriveRelativePathWithoutEnc = str_replace('.enc', '', $gdriveRelativePath);
                $localPath = $this->basePath . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $gdriveRelativePathWithoutEnc);
            }

            // Check if file already exists
            if (File::exists($localPath)) {
                $this->skippedCount++;
                return;
            }

            // Ensure directory exists
            $directory = dirname($localPath);
            if (!File::exists($directory)) {
                File::makeDirectory($directory, 0755, true);
            }

            if ($skipDecryption) {
                // Download encrypted file directly
                $this->driveService->downloadFile($upload->gdrive_file_id, $localPath);
                $this->downloadedCount++;

                Log::info("Downloaded (encrypted): {$upload->gdrive_path} -> {$localPath}");
            } else {
                // Download to temp, decrypt, then save
                $encryptedTempPath = storage_path('app/temp_' . md5($upload->gdrive_file_id) . '.enc');

                $this->driveService->downloadFile($upload->gdrive_file_id, $encryptedTempPath);
                $this->downloadedCount++;

                // Decrypt to final location
                $this->encryptionService->decryptFile(
                    $encryptedTempPath,
                    $localPath,
                    $upload->encryption_iv
                );

                $this->decryptedCount++;

                // Clean up temp file
                File::delete($encryptedTempPath);

                Log::info("Downloaded and decrypted: {$upload->gdrive_path} -> {$localPath}");
            }
        } catch (\Exception $e) {
            $this->failedCount++;
            Log::error("Download/decrypt failed for {$upload->gdrive_path}", ['error' => $e->getMessage()]);

            // Clean up temp file on error
            if (isset($encryptedTempPath) && File::exists($encryptedTempPath)) {
                File::delete($encryptedTempPath);
            }
        }
    }
}
