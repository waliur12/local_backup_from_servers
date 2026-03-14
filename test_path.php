<?php

require __DIR__.'/vendor/autoload.php';
$app = require_once __DIR__.'/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

$firstPending = App\Models\GdriveUpload::where('is_uploaded', false)
    ->where('attempts', '<', 3)
    ->first();

if ($firstPending) {
    echo "Path: " . $firstPending->local_path . "\n";
    $path = str_replace('\\', '/', $firstPending->local_path);
    echo "Normalized: " . $path . "\n";
    $pos = strpos($path, 'uploads/');
    
    if ($pos !== false) {
        $afterUploads = substr($path, $pos);
        echo "After uploads: " . $afterUploads . "\n";
        $dir = dirname($afterUploads);
        echo "Dirname: " . $dir . "\n";
        $relativeFolder = rtrim($dir, '/');
        echo "Relative folder: " . $relativeFolder . "\n";
    } else {
        echo "Uploads not found in path.\n";
    }
} else {
    echo "No pending files.\n";
}
