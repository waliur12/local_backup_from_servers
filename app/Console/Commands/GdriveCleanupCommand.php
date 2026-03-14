<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use App\Models\GdriveUpload;

class GdriveCleanupCommand extends Command
{
    protected $signature = 'gdrive:cleanup
                            {--force : Delete all encrypted files, including failed uploads}
                            {--dry-run : Show what would be deleted without actually deleting}';

    protected $description = 'Cleanup encrypted files that have been successfully uploaded';

    public function handle()
    {
        $force = $this->option('force');
        $dryRun = $this->option('dry-run');

        $this->info('Starting cleanup of encrypted files...');
        $this->newLine();

        // Get all uploaded files with encrypted copies
        $uploaded = GdriveUpload::where('is_uploaded', true)
            ->where('is_encrypted', true)
            ->whereNotNull('encrypted_path')
            ->get();

        $this->info("Found {$uploaded->count()} uploaded files with encrypted copies");

        // Get failed uploads (encrypted but not uploaded, max attempts reached)
        $failed = GdriveUpload::where('is_uploaded', false)
            ->where('is_encrypted', true)
            ->where('attempts', '>=', 3)
            ->whereNotNull('encrypted_path')
            ->get();

        $this->warn("Found {$failed->count()} failed uploads (max attempts reached)");

        // Get pending uploads (encrypted but not uploaded yet)
        $pending = GdriveUpload::where('is_uploaded', false)
            ->where('is_encrypted', true)
            ->where('attempts', '<', 3)
            ->whereNotNull('encrypted_path')
            ->get();

        $this->info("Found {$pending->count()} pending uploads (not failed, still retrying)");
        $this->newLine();

        // Show summary
        $this->table(
            ['Category', 'Count', 'Action'],
            [
                ['Successfully Uploaded', $uploaded->count(), 'Will delete'],
                ['Failed (3+ attempts)', $failed->count(), $force ? 'Will delete' : 'Will keep'],
                ['Pending (< 3 attempts)', $pending->count(), 'Will keep'],
            ]
        );

        $this->newLine();

        if ($dryRun) {
            $this->info('DRY RUN - No files will be deleted');
            $this->showFileList($uploaded, 'Successfully Uploaded (would delete)');
            if ($force) {
                $this->showFileList($failed, 'Failed Uploads (would delete)');
            }
            return Command::SUCCESS;
        }

        // Confirm deletion
        if (!$this->confirm('Do you want to proceed with cleanup?')) {
            $this->info('Cleanup cancelled');
            return Command::SUCCESS;
        }

        // Delete uploaded files
        $deletedUploaded = $this->deleteEncryptedFiles($uploaded, 'Successfully Uploaded');

        // Delete failed files if --force
        $deletedFailed = 0;
        if ($force) {
            $this->warn('Force mode: Deleting failed uploads...');
            $deletedFailed = $this->deleteEncryptedFiles($failed, 'Failed Uploads');
        }

        $this->newLine(2);
        $this->info('=== Cleanup Summary ===');
        $this->info("Deleted (uploaded): {$deletedUploaded}");
        if ($force) {
            $this->info("Deleted (failed): {$deletedFailed}");
        }
        $this->info("Total deleted: " . ($deletedUploaded + $deletedFailed));

        // Check remaining files
        $encryptedDir = storage_path('app/encrypted');
        if (is_dir($encryptedDir)) {
            $remainingFiles = glob($encryptedDir . '/*.enc');
            $this->info("Files remaining on disk: " . count($remainingFiles));

            if (count($remainingFiles) > 0 && !$force) {
                $this->newLine();
                $this->warn("There are still encrypted files on disk.");
                $this->warn("These are likely pending uploads or failed uploads.");
                $this->warn("Use --force to delete failed uploads too.");
            }
        }

        return Command::SUCCESS;
    }

    private function deleteEncryptedFiles($uploads, string $category): int
    {
        $this->info("Deleting {$category}...");
        $bar = $this->output->createProgressBar($uploads->count());

        $deleted = 0;
        foreach ($uploads as $upload) {
            if (File::exists($upload->encrypted_path)) {
                try {
                    File::delete($upload->encrypted_path);
                    $deleted++;
                } catch (\Exception $e) {
                    Log::error("Failed to delete: {$upload->encrypted_path} - " . $e->getMessage());
                }
            }
            $bar->advance();
        }

        $bar->finish();
        $this->newLine();

        return $deleted;
    }

    private function showFileList($uploads, string $title): void
    {
        $this->newLine();
        $this->info("=== {$title} ===");

        $count = min($uploads->count(), 10);
        foreach ($uploads->take($count) as $upload) {
            $exists = File::exists($upload->encrypted_path) ? '✓' : '✗';
            $this->line("[{$exists}] {$upload->encrypted_path}");
        }

        if ($uploads->count() > 10) {
            $this->line("... and " . ($uploads->count() - 10) . " more files");
        }
    }
}
