<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use App\Services\EncryptionService;
use ZipArchive;

class DecryptZipCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'backup:decrypt {zip_path : The absolute or relative path to the ZIP file} {--output= : Optional custom output directory}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Unzip and decrypt a backup ZIP file';

    private EncryptionService $encryptionService;

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $zipPath = $this->argument('zip_path');

        if (!File::exists($zipPath)) {
            $this->error("ZIP file not found: {$zipPath}");
            return Command::FAILURE;
        }

        try {
            $this->encryptionService = new EncryptionService();
        } catch (\Exception $e) {
            $this->error("Failed to initialize encryption: " . $e->getMessage());
            return Command::FAILURE;
        }

        $zipInfo = pathinfo($zipPath);
        $zipDir = $zipInfo['dirname'];
        $zipFilename = $zipInfo['filename'];

        // Determine output directory
        $outputDir = $this->option('output');
        if (!$outputDir) {
            $outputDir = $zipDir . DIRECTORY_SEPARATOR . $zipFilename . '_decrypted';
        }

        if (!File::exists($outputDir)) {
            File::makeDirectory($outputDir, 0755, true);
        }

        $this->info("Extracting ZIP file to: {$outputDir}");

        $zip = new ZipArchive();
        if ($zip->open($zipPath) === true) {
            $zip->extractTo($outputDir);
            $zip->close();
        } else {
            $this->error("Failed to open ZIP file.");
            return Command::FAILURE;
        }

        $manifestPath = $outputDir . DIRECTORY_SEPARATOR . 'manifest.json';
        $manifest = [];

        if (File::exists($manifestPath)) {
            $manifestData = json_decode(File::get($manifestPath), true);
            if (isset($manifestData['files'])) {
                $manifest = collect($manifestData['files'])->keyBy('zip_entry')->toArray();
            }
        } else {
            $this->warn("No manifest.json found in the ZIP. Files will be decrypted with their current names minus the .enc extension.");
        }

        $encryptedFiles = File::files($outputDir);
        $decryptedCount = 0;

        $bar = $this->output->createProgressBar(count($encryptedFiles));
        $bar->setFormat('verbose');

        foreach ($encryptedFiles as $file) {
            $filename = $file->getFilename();

            if ($filename === 'manifest.json') {
                $bar->advance();
                continue;
            }

            if ($file->getExtension() === 'enc') {
                $originalName = str_replace('.enc', '', $filename);
                $iv = null;

                if (isset($manifest[$filename])) {
                    // Use original filename from manifest if available
                    $originalName = $manifest[$filename]['filename'];
                    $iv = $manifest[$filename]['encryption_iv'] ?? null;
                }

                $encryptedPath = $file->getRealPath();
                $decryptedPath = $outputDir . DIRECTORY_SEPARATOR . $originalName;

                try {
                    $this->encryptionService->decryptFile($encryptedPath, $decryptedPath, $iv);
                    // Delete the encrypted file after successful decryption
                    File::delete($encryptedPath);
                    $decryptedCount++;
                } catch (\Exception $e) {
                    $this->error("\nFailed to decrypt {$filename}: " . $e->getMessage());
                }
            }
            
            $bar->advance();
        }

        $bar->finish();
        $this->newLine(2);

        // Optional: Clean up manifest.json
        if (File::exists($manifestPath)) {
            File::delete($manifestPath);
        }

        $this->info("✅ Successfully decrypted {$decryptedCount} files.");
        $this->info("📁 Decrypted files are located in: {$outputDir}");

        return Command::SUCCESS;
    }
}
