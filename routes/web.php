<?php

use Illuminate\Support\Facades\Route;
use App\Models\GdriveUpload;
use App\Services\GoogleDriveService;
use App\Services\EncryptionService;
use Illuminate\Support\Facades\File;
use Google\Client;
use Illuminate\Support\Facades\Storage;

Route::get('/google/auth', function () {
    $client = new Client();
    $client->setClientId(config('google.client_id'));
    $client->setClientSecret(config('google.client_secret'));
    $client->setRedirectUri(config('google.redirect_uri'));
    $client->addScope(Google\Service\Drive::DRIVE_FILE);
    $client->setAccessType('offline');
    $client->setPrompt('consent'); // Force to get refresh token

    $authUrl = $client->createAuthUrl();

    return redirect($authUrl);
});

Route::get('/google/callback', function () {
    if (!request()->has('code')) {
        return 'Error: No authorization code received. Please try again.';
    }

    $client = new Client();
    $client->setClientId(config('google.client_id'));
    $client->setClientSecret(config('google.client_secret'));
    $client->setRedirectUri(config('google.redirect_uri'));
    $client->addScope(Google\Service\Drive::DRIVE_FILE);
    $client->setAccessType('offline');

    try {
        // Exchange authorization code for access token
        $token = $client->fetchAccessTokenWithAuthCode(request('code'));

        if (isset($token['error'])) {
            return 'Error getting token: ' . ($token['error_description'] ?? $token['error']);
        }

        // Ensure we have a refresh token
        if (!isset($token['refresh_token'])) {
            return 'Warning: No refresh token received. Token will expire. Please revoke access at https://myaccount.google.com/permissions and re-authenticate.';
        }

        // Save token to storage/app/google_token.json
        $tokenPath = storage_path('app/google_token.json');

        // Ensure directory exists
        if (!File::exists(dirname($tokenPath))) {
            File::makeDirectory(dirname($tokenPath), 0755, true);
        }

        file_put_contents($tokenPath, json_encode($token, JSON_PRETTY_PRINT));

        // Verify token was saved
        if (!file_exists($tokenPath)) {
            return 'Error: Failed to save token file at: ' . $tokenPath;
        }

        $savedToken = json_decode(file_get_contents($tokenPath), true);

        return view('google-auth-success', [
            'tokenPath' => $tokenPath,
            'hasRefreshToken' => isset($savedToken['refresh_token']),
            'expiresIn' => $savedToken['expires_in'] ?? 'unknown',
            'tokenPreview' => substr($savedToken['access_token'] ?? '', 0, 20) . '...'
        ]);

    } catch (\Exception $e) {
        return 'Authentication error: ' . $e->getMessage();
    }
});

Route::get('/google/test', function () {
    $tokenPath = storage_path('app/google_token.json');

    if (!file_exists($tokenPath)) {
        return response()->json([
            'error' => 'Token file not found',
            'expected_path' => $tokenPath,
            'storage_path' => storage_path('app'),
            'exists' => file_exists(storage_path('app'))
        ]);
    }

    $token = json_decode(file_get_contents($tokenPath), true);

    return response()->json([
        'token_path' => $tokenPath,
        'file_exists' => true,
        'has_access_token' => isset($token['access_token']),
        'has_refresh_token' => isset($token['refresh_token']),
        'token_keys' => array_keys($token),
        'expires_in' => $token['expires_in'] ?? null,
        'created' => $token['created'] ?? null,
    ]);
});

// Browse uploaded files
Route::get('/gdrive/browse', function () {
    $perPage = request('per_page', 50);
    $search = request('search');

    $query = GdriveUpload::where('is_uploaded', true)
        ->orderBy('uploaded_at', 'desc');

    if ($search) {
        $query->where('local_path', 'like', "%{$search}%");
    }

    $files = $query->paginate($perPage);

    return view('gdrive-browse', compact('files', 'search'));
});

// Download and decrypt single file
Route::get('/gdrive/download/{id}', function ($id) {
    $upload = GdriveUpload::findOrFail($id);

    if (!$upload->is_uploaded) {
        return response()->json(['error' => 'File not uploaded to Google Drive'], 404);
    }

    try {
        $driveService = new GoogleDriveService();
        $encryptionService = new EncryptionService();

        // Download encrypted file to temp location
        $tempPath = storage_path('app/temp_download_' . uniqid() . '.enc');
        $driveService->downloadFile($upload->gdrive_file_id, $tempPath);

        // Decrypt file
        $decryptedPath = storage_path('app/temp_decrypted_' . uniqid() . '.file');
        $encryptionService->decryptFile($tempPath, $decryptedPath, $upload->encryption_iv);

        // Clean up encrypted temp file
        File::delete($tempPath);

        // Get original filename
        $originalFilename = str_replace('.enc', '', basename($upload->gdrive_path));

        // Return file for download
        return response()->download($decryptedPath, $originalFilename)->deleteFileAfterSend(true);
    } catch (\Exception $e) {
        return response()->json(['error' => $e->getMessage()], 500);
    }
});

// Download encrypted file (no decryption)
Route::get('/gdrive/download-encrypted/{id}', function ($id) {
    $upload = GdriveUpload::findOrFail($id);

    if (!$upload->is_uploaded) {
        return response()->json(['error' => 'File not uploaded to Google Drive'], 404);
    }

    try {
        $driveService = new GoogleDriveService();

        // Download encrypted file
        $tempPath = storage_path('app/temp_download_' . uniqid() . '.enc');
        $driveService->downloadFile($upload->gdrive_file_id, $tempPath);

        $filename = basename($upload->gdrive_path);

        return response()->download($tempPath, $filename)->deleteFileAfterSend(true);
    } catch (\Exception $e) {
        return response()->json(['error' => $e->getMessage()], 500);
    }
});

// Get file info
Route::get('/gdrive/info/{id}', function ($id) {
    $upload = GdriveUpload::with('mediaDownload')->findOrFail($id);

    return response()->json([
        'id' => $upload->id,
        'media_download_id' => $upload->media_download_id,
        'local_path' => $upload->local_path,
        'gdrive_file_id' => $upload->gdrive_file_id,
        'gdrive_path' => $upload->gdrive_path,
        'original_size' => $upload->original_size,
        'encrypted_size' => $upload->encrypted_size,
        'uploaded_at' => $upload->uploaded_at,
        'encryption_iv' => $upload->encryption_iv ? 'Present' : 'None',
    ]);
});
