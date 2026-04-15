<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use App\Models\GdriveUpload;
use App\Services\EncryptionService;
use ZipArchive;

class ZipEncryptedCommand extends Command
{
    protected $signature = 'backup:zip {--limit=50000 : Number of files per ZIP} {--max-batches=1 : Maximum number of batches to run (0 for unlimited)} {--already-encrypted : Zip already encrypted files without re-encrypting}';
    protected $description = 'Encrypt files, create ZIP archives by folder, and mark as uploaded';

    private EncryptionService $encryptionService;

    public function handle()
    {
        $this->info('Starting ZIP creation process...');
        DB::connection()->disableQueryLog();

        $limit = (int) $this->option('limit');
        $maxBatches = (int) $this->option('max-batches');
        $batchCount = 0;

        try {
            $this->encryptionService = new EncryptionService();
        } catch (\Exception $e) {
            $this->error("Failed to initialize encryption: " . $e->getMessage());
            return Command::FAILURE;
        }

        while (true) {
            if ($maxBatches > 0 && $batchCount >= $maxBatches) {
                $this->info("Reached the maximum number of batches ({$maxBatches}). Stopping.");
                break;
            }

            // Find one pending file, excluding ones that failed multiple times
            $query = GdriveUpload::where('is_uploaded', false)
                ->where('attempts', '<', 3);

            if ($this->option('already-encrypted')) {
                $query->where('is_encrypted', true);
            }

            $firstPending = $query->first();

            if (!$firstPending) {
                $this->info('✅ All files have been successfully processed and zipped!');
                break;
            }

            $relativeFolder = $this->extractRelativeFolder($firstPending->local_path);

            if (!$relativeFolder) {
                $this->error("Could not extract relative folder for path: {$firstPending->local_path}");
                $firstPending->recordFailure("Could not extract relative folder");
                continue;
            }

            $this->info("Found pending files in folder: {$relativeFolder}");

            // Process a batch for this folder
            $success = $this->processBatch($relativeFolder, $limit);

            if (!$success) {
                $this->error("Failed to process batch for {$relativeFolder}. Stopping to prevent infinite loops.");
                return Command::FAILURE;
            }

            $batchCount++;
        }

        return Command::SUCCESS;
    }

    private function extractRelativeFolder(string $localPath): ?string
    {
        $path = str_replace('\\', '/', $localPath);
        $pos = strpos($path, 'uploads/');

        if ($pos !== false) {
            $afterUploads = substr($path, $pos);
            $dir = dirname($afterUploads);
            $relativeFolder = rtrim($dir, '/');

            // If the path was just a directory like "uploads/", dirname returns "."
            if ($relativeFolder === '.' || $relativeFolder === '' || $relativeFolder === 'uploads') {
                return null;
            }

            return $relativeFolder;
        }

        return null;
    }

    private function processBatch(string $relativeFolder, int $limit): bool
    {
        $backslashFolder = str_replace('/', '\\', $relativeFolder);
        $backslashFolderEscaped = str_replace('\\', '\\\\', $backslashFolder);

        $query = GdriveUpload::where('is_uploaded', false)
            ->where('attempts', '<', 3)
            ->where(function($q) use ($relativeFolder, $backslashFolder, $backslashFolderEscaped) {
                $q->where(function($q2) use ($relativeFolder) {
                    $q2->where('local_path', 'LIKE', '%' . $relativeFolder . '/%')
                       ->where('local_path', 'NOT LIKE', '%' . $relativeFolder . '/%/%')
                       ->where('local_path', 'NOT LIKE', '%' . $relativeFolder . '/%\\\\%');
                })->orWhere(function($q2) use ($backslashFolderEscaped) {
                    $q2->where('local_path', 'LIKE', '%' . $backslashFolderEscaped . '\\\\%')
                       ->where('local_path', 'NOT LIKE', '%' . $backslashFolderEscaped . '\\\\%\\\\%')
                       ->where('local_path', 'NOT LIKE', '%' . $backslashFolderEscaped . '\\\\%/%');
                });
            });

        if ($this->option('already-encrypted')) {
            $query->where('is_encrypted', true);
        }

        $files = $query->orderBy('id')
            ->take($limit)
            ->get();

        if ($files->isEmpty()) {
            return false;
        }

        $this->info("Taking {$files->count()} files from {$relativeFolder}...");

        $baseOutputPath = env('ZIP_OUTPUT_PATH');
        if (!empty($baseOutputPath)) {
            $targetDir = rtrim($baseOutputPath, '/\\') . DIRECTORY_SEPARATOR . $relativeFolder;
        } else {
            $targetDir = base_path($relativeFolder);
        }

        if (!File::exists($targetDir)) {
            File::makeDirectory($targetDir, 0755, true);
        }
        if (!is_writable($targetDir)) {
            $this->error("Target directory is not writable: {$targetDir}");
            return false;
        }

        // Ensure ZIP temp dir is on the same drive to avoid rename failures on Windows
        $zipTempDir = $targetDir . DIRECTORY_SEPARATOR . '_zip_tmp';
        if (!File::exists($zipTempDir)) {
            File::makeDirectory($zipTempDir, 0755, true);
        }
        if (!is_writable($zipTempDir)) {
            $this->error("ZIP temp directory is not writable: {$zipTempDir}");
            return false;
        }
        @ini_set('zip.tempdir', $zipTempDir);

        // Determine next batch number by checking existing zip files
        $existingZips = glob($targetDir . '/*.zip');
        $batchNumber = count($existingZips) + 1;
        $batchName = sprintf('%04d', $batchNumber);
        $zipFilename = $batchName . '.zip';
        $zipPath = $targetDir . DIRECTORY_SEPARATOR . $zipFilename;
        if (File::exists($zipPath)) {
            if (!@unlink($zipPath)) {
                $this->error("Cannot overwrite existing ZIP file: {$zipPath}");
                return false;
            }
        }

        // Temporary encryption folder
        $tempEncDir = $targetDir . DIRECTORY_SEPARATOR . $batchName;
        if (!File::exists($tempEncDir)) {
            File::makeDirectory($tempEncDir, 0755, true);
        }

        $this->info("Creating ZIP file: {$zipPath}");
        $zip = new ZipArchive();

        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            $this->error("Failed to create ZIP file: {$zipPath}");
            return false;
        }

        $this->info("Encrypting files to temporary folder and streaming into ZIP: {$tempEncDir}");
        $bar = $this->output->createProgressBar($files->count());
        $bar->setFormat('verbose');

        $manifestPath = $tempEncDir . DIRECTORY_SEPARATOR . 'manifest.json';
        $manifestHandle = fopen($manifestPath, 'wb');
        if ($manifestHandle === false) {
            $zip->close();
            $this->error("Failed to create manifest file: {$manifestPath}");
            return false;
        }

        fwrite($manifestHandle, "{\n");
        fwrite($manifestHandle, '"folder":' . json_encode($relativeFolder, JSON_UNESCAPED_SLASHES) . ",\n");
        fwrite($manifestHandle, '"batch_number":' . $batchNumber . ",\n");
        fwrite($manifestHandle, '"created_at":' . json_encode(now()->toIso8601String(), JSON_UNESCAPED_SLASHES) . ",\n");
        fwrite($manifestHandle, '"files":[');

        $manifestCount = 0;
        $idsPath = $tempEncDir . DIRECTORY_SEPARATOR . 'zipped_ids.txt';
        $idsHandle = fopen($idsPath, 'wb');
        if ($idsHandle === false) {
            fclose($manifestHandle);
            $zip->close();
            $this->error("Failed to create ids file: {$idsPath}");
            return false;
        }

        $filesToDelete = [];

        foreach ($files as $upload) {
            $filename = basename($upload->local_path);
            $zipEntryName = $filename . '.enc';

            try {
                if ($this->option('already-encrypted')) {
                    if (!$upload->encrypted_path || !File::exists($upload->encrypted_path)) {
                        $upload->recordFailure('Encrypted file not found on disk');
                        $bar->advance();
                        continue;
                    }
                    $encryptedPath = $upload->encrypted_path;
                } else {
                    if (!File::exists($upload->local_path)) {
                        $upload->recordFailure('Local file not found');
                        $bar->advance();
                        continue;
                    }

                    $encryptedPath = $tempEncDir . DIRECTORY_SEPARATOR . $filename . '.enc';
                    $iv = $this->encryptionService->encryptFile($upload->local_path, $encryptedPath);
                    $encryptedSize = File::size($encryptedPath);
                    $upload->markAsEncrypted($encryptedPath, $iv, $encryptedSize);
                }

                if ($zip->addFile($encryptedPath, $zipEntryName)) {
                    if ($this->option('already-encrypted')) {
                        $filesToDelete[] = $encryptedPath;
                    }
                    fwrite($idsHandle, $upload->id . "\n");

                    $manifestItem = [
                        'id' => $upload->id,
                        'filename' => $filename,
                        'zip_entry' => $zipEntryName,
                        'original_path' => $upload->local_path,
                        'encryption_iv' => $upload->encryption_iv,
                        'original_size' => $upload->original_size,
                        'encrypted_size' => $upload->encrypted_size,
                    ];

                    if ($manifestCount > 0) {
                        fwrite($manifestHandle, ",\n");
                    } else {
                        fwrite($manifestHandle, "\n");
                    }

                    fwrite($manifestHandle, json_encode($manifestItem, JSON_UNESCAPED_SLASHES));
                    $manifestCount++;
                } else {
                    $upload->recordFailure('Failed to add file to ZIP');
                }
            } catch (\Exception $e) {
                $upload->recordFailure('Encryption failed: ' . $e->getMessage());
            }

            $bar->advance();
        }

        fwrite($manifestHandle, "\n],\n");
        fwrite($manifestHandle, '"total_files":' . $manifestCount . "\n");
        fwrite($manifestHandle, "}\n");
        fclose($manifestHandle);
        fclose($idsHandle);
        $bar->finish();
        $this->newLine();

        if ($manifestCount === 0) {
            $zip->close();
            $this->error("Failed to add any files to the ZIP.");
            return false;
        }

        $zip->addFile($manifestPath, 'manifest.json');

        $zip->close();
        $bar->finish();
        $this->newLine();

        if ($this->option('already-encrypted')) {
            $this->info("Cleaning up already encrypted files...");
            foreach ($filesToDelete as $fileToDelete) {
                @unlink($fileToDelete);
            }
        }

        $this->info("ZIP created successfully. Updating database...");

        // Track file based on is_upload true when create zip successfully
        $this->info("Updating records in chunks...");
        $idsHandle = fopen($idsPath, 'rb');
        if ($idsHandle !== false) {
            $chunkIds = [];
            $updatedCount = 0;
            while (($line = fgets($idsHandle)) !== false) {
                $id = (int) trim($line);
                if ($id > 0) {
                    $chunkIds[] = $id;
                }

                if (count($chunkIds) >= 1000) {
                    GdriveUpload::whereIn('id', $chunkIds)->update([
                        'is_uploaded' => true,
                        'uploaded_at' => now(),
                    ]);
                    $updatedCount += count($chunkIds);
                    $chunkIds = [];
                }
            }

            if (!empty($chunkIds)) {
                GdriveUpload::whereIn('id', $chunkIds)->update([
                    'is_uploaded' => true,
                    'uploaded_at' => now(),
                ]);
                $updatedCount += count($chunkIds);
            }

            fclose($idsHandle);
            $this->info("Updated {$updatedCount} records.");
        } else {
            $this->error("Failed to read ids file for updates: {$idsPath}");
        }

        $this->info("Cleaning up temporary encryption files...");
        if (!$this->deleteDirectoryWithRetries($tempEncDir, 5, 300)) {
            $this->error("Failed to delete temporary folder after retries: {$tempEncDir}");
        }

        $this->info("Batch completed! {$zipPath}");
        $this->newLine();

        return true;
    }

    private function deleteDirectoryWithRetries(string $dir, int $retries, int $delayMs): bool
    {
        if (!File::exists($dir)) {
            return true;
        }

        for ($i = 0; $i <= $retries; $i++) {
            // Try to delete files first to release locks
            try {
                $files = File::allFiles($dir);
                foreach ($files as $file) {
                    @unlink($file->getPathname());
                }
            } catch (\Exception $e) {
                // Ignore and retry deletion below
            }

            if (@File::deleteDirectory($dir)) {
                return true;
            }

            usleep($delayMs * 1000);
        }

        return false;
    }
}