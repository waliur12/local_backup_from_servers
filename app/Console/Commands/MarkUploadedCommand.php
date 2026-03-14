<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use App\Models\GdriveUpload;

class MarkUploadedCommand extends Command
{
    protected $signature = 'backup:mark-uploaded
                            {--folder= : Folder path (e.g., uploads/category_cover)}
                            {--batch= : Batch number within the folder}
                            {--limit=50000 : Files per batch (must match zip command)}';

    protected $description = 'Mark a folder batch as uploaded after manual upload to Google Drive';

    public function handle()
    {
        $folder = $this->option('folder');
        $batchNumber = $this->option('batch');
        $filesPerBatch = (int) $this->option('limit');

        if (!$folder || !$batchNumber) {
            $this->error('Please specify both --folder=path and --batch=N');
            return Command::FAILURE;
        }

        $batchNumber = (int) $batchNumber;
        $folderPattern = "%{$folder}%";

        $this->info("Marking batch #{$batchNumber} in folder '{$folder}' as uploaded...");
        $this->newLine();

        // Get files for this folder batch
        $files = DB::table('gdrive_uploads')
            ->whereRaw("local_path LIKE ?", [$folderPattern])
            ->where('is_uploaded', false)
            ->orderBy('id')
            ->take($filesPerBatch)
            ->get()
            ->map(fn($row) => GdriveUpload::find($row->id));

        if ($files->isEmpty()) {
            $this->warn("No pending files found for {$folder} batch #{$batchNumber}");
            $this->info("This batch may already be marked as uploaded.");
            return Command::SUCCESS;
        }

        $this->info("Found {$files->count()} files in {$folder} batch #{$batchNumber}");

        // Confirm
        if (!$this->confirm("Mark these {$files->count()} files as uploaded?")) {
            $this->info('Cancelled');
            return Command::SUCCESS;
        }

        // Update records
        $zipFilename = sprintf('%04d.zip', $batchNumber);

        $updated = 0;
        $bar = $this->output->createProgressBar($files->count());

        foreach ($files as $upload) {
            $upload->update([
                'is_uploaded' => true,
                'uploaded_at' => now(),
                'gdrive_path' => "{$folder}/{$zipFilename}",
                'gdrive_file_id' => 'manual_upload_' . md5($folder . $batchNumber),
            ]);
            $updated++;
            $bar->advance();
        }

        $bar->finish();
        $this->newLine(2);

        $this->info("✅ Marked {$updated} files as uploaded");
        $this->info("ZIP: {$folder}/{$zipFilename}");

        // Show folder progress
        $this->showFolderProgress($folder, $filesPerBatch);

        return Command::SUCCESS;
    }

    private function showFolderProgress(string $folder, int $filesPerBatch): void
    {
        $folderPattern = "%{$folder}%";

        $total = DB::table('gdrive_uploads')
            ->whereRaw("local_path LIKE ?", [$folderPattern])
            ->count();

        $uploaded = DB::table('gdrive_uploads')
            ->whereRaw("local_path LIKE ?", [$folderPattern])
            ->where('is_uploaded', true)
            ->count();

        $pending = $total - $uploaded;
        $totalBatches = ceil($total / $filesPerBatch);
        $completedBatches = floor($uploaded / $filesPerBatch);
        $percentage = round(($uploaded / $total) * 100, 2);

        $this->newLine();
        $this->info("📊 Folder Progress: {$folder}");
        $this->info("   Files: {$uploaded} / {$total} ({$percentage}%)");
        $this->info("   Batches: {$completedBatches} / {$totalBatches}");
        $this->info("   Remaining: {$pending} files");

        if ($pending > 0) {
            $nextBatch = $completedBatches + 1;
            $this->newLine();
            $this->info("📤 Next steps:");
            $this->info("   php artisan backup:zip --folder=\"{$folder}\" --batch={$nextBatch} --cleanup");
        } else {
            $this->info("   ✅ This folder is complete!");
        }
    }
}
