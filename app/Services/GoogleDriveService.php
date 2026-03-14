<?php

namespace App\Services;

use Google\Client;
use Google\Service\Drive;
use Google\Service\Drive\DriveFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;

class GoogleDriveService
{
    private Client $client;
    private Drive $service;
    private string $rootFolderId;

    public function __construct()
    {
        $this->client = new Client();
        $this->client->setClientId(config('google.client_id'));
        $this->client->setClientSecret(config('google.client_secret'));
        $this->client->setRedirectUri(config('google.redirect_uri'));
        $this->client->addScope(Drive::DRIVE_FILE);

        // Load access token from storage
        $this->loadAccessToken();

        $this->service = new Drive($this->client);
        $this->rootFolderId = config('google.folder_id', 'root');
    }

    /**
     * Load access token from storage
     */
    private function loadAccessToken(): void
    {
        // Try multiple token locations
        $tokenPaths = [
            storage_path('app/google_token.json'),
            storage_path('google_token.json'),
            base_path('google_token.json'),
        ];

        $tokenPath = null;
        foreach ($tokenPaths as $path) {
            if (file_exists($path)) {
                $tokenPath = $path;
                break;
            }
        }

        if (!$tokenPath) {
            throw new \Exception('Google Drive token not found. Please authenticate first at: ' . url('/google/auth'));
        }

        $tokenContent = file_get_contents($tokenPath);
        if (empty($tokenContent)) {
            throw new \Exception('Google Drive token file is empty. Please re-authenticate at: ' . url('/google/auth'));
        }

        $accessToken = json_decode($tokenContent, true);

        if (!$accessToken || !isset($accessToken['access_token'])) {
            throw new \Exception('Invalid token format. Please re-authenticate at: ' . url('/google/auth'));
        }

        $this->client->setAccessToken($accessToken);

        // Refresh token if expired
        if ($this->client->isAccessTokenExpired()) {
            if ($this->client->getRefreshToken()) {
                $newToken = $this->client->fetchAccessTokenWithRefreshToken($this->client->getRefreshToken());

                if (isset($newToken['error'])) {
                    throw new \Exception('Token refresh failed: ' . ($newToken['error_description'] ?? $newToken['error']) . '. Please re-authenticate at: ' . url('/google/auth'));
                }

                file_put_contents($tokenPath, json_encode($newToken));
            } else {
                throw new \Exception('Google Drive token expired and no refresh token available. Please re-authenticate at: ' . url('/google/auth'));
            }
        }
    }

    /**
     * Create folder structure in Google Drive
     */
    public function createFolderStructure(string $path): string
    {
        $folders = explode('/', trim($path, '/'));
        $parentId = $this->rootFolderId;

        foreach ($folders as $folderName) {
            if (empty($folderName)) continue;

            // Check if folder exists
            $folderId = $this->findFolder($folderName, $parentId);

            if (!$folderId) {
                // Create folder
                $fileMetadata = new DriveFile([
                    'name' => $folderName,
                    'mimeType' => 'application/vnd.google-apps.folder',
                    'parents' => [$parentId]
                ]);

                $folder = $this->service->files->create($fileMetadata, [
                    'fields' => 'id'
                ]);

                $folderId = $folder->id;
                Log::info("Created Google Drive folder: {$folderName} (ID: {$folderId})");
            }

            $parentId = $folderId;
        }

        return $parentId;
    }

    /**
     * Find folder by name and parent ID
     */
    private function findFolder(string $name, string $parentId): ?string
    {
        try {
            $query = "name = '{$name}' and '{$parentId}' in parents and mimeType = 'application/vnd.google-apps.folder' and trashed = false";

            $results = $this->service->files->listFiles([
                'q' => $query,
                'fields' => 'files(id, name)',
                'pageSize' => 1
            ]);

            if (count($results->getFiles()) > 0) {
                return $results->getFiles()[0]->getId();
            }
        } catch (\Exception $e) {
            Log::error("Error finding folder: " . $e->getMessage());
        }

        return null;
    }

    /**
     * Upload file to Google Drive
     */
    public function uploadFile(string $localPath, string $remotePath, string $mimeType = 'application/octet-stream'): array
    {
        if (!file_exists($localPath)) {
            throw new \Exception("File not found: {$localPath}");
        }

        // Parse remote path to get folder structure and filename
        $pathInfo = pathinfo($remotePath);
        $folderPath = $pathInfo['dirname'];
        $fileName = $pathInfo['basename'];

        // Create folder structure
        $folderId = $this->createFolderStructure($folderPath);

        // Check if file already exists
        $existingFileId = $this->findFile($fileName, $folderId);

        if ($existingFileId) {
            Log::info("File already exists in Google Drive: {$remotePath}");
            return [
                'id' => $existingFileId,
                'path' => $remotePath,
                'action' => 'skipped'
            ];
        }

        // Upload file
        $fileMetadata = new DriveFile([
            'name' => $fileName,
            'parents' => [$folderId]
        ]);

        $content = file_get_contents($localPath);

        $file = $this->service->files->create($fileMetadata, [
            'data' => $content,
            'mimeType' => $mimeType,
            'uploadType' => 'multipart',
            'fields' => 'id, name, size'
        ]);

        Log::info("Uploaded to Google Drive: {$remotePath} (ID: {$file->id}, Size: {$file->size})");

        return [
            'id' => $file->id,
            'path' => $remotePath,
            'size' => $file->size,
            'action' => 'uploaded'
        ];
    }

    /**
     * Find file by name and parent ID
     */
    private function findFile(string $name, string $parentId): ?string
    {
        try {
            $query = "name = '{$name}' and '{$parentId}' in parents and trashed = false";

            $results = $this->service->files->listFiles([
                'q' => $query,
                'fields' => 'files(id, name)',
                'pageSize' => 1
            ]);

            if (count($results->getFiles()) > 0) {
                return $results->getFiles()[0]->getId();
            }
        } catch (\Exception $e) {
            Log::error("Error finding file: " . $e->getMessage());
        }

        return null;
    }

    /**
     * Delete file from Google Drive
     */
    public function deleteFile(string $fileId): bool
    {
        try {
            $this->service->files->delete($fileId);
            return true;
        } catch (\Exception $e) {
            Log::error("Error deleting file: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Upload file with chunked upload for large files
     */
    public function uploadLargeFile(string $localPath, string $remotePath, int $chunkSize = 5 * 1024 * 1024): array
    {
        if (!file_exists($localPath)) {
            throw new \Exception("File not found: {$localPath}");
        }

        $pathInfo = pathinfo($remotePath);
        $folderPath = $pathInfo['dirname'];
        $fileName = $pathInfo['basename'];

        $folderId = $this->createFolderStructure($folderPath);

        // Check if file already exists
        $existingFileId = $this->findFile($fileName, $folderId);
        if ($existingFileId) {
            return [
                'id' => $existingFileId,
                'path' => $remotePath,
                'action' => 'skipped'
            ];
        }

        $fileMetadata = new DriveFile([
            'name' => $fileName,
            'parents' => [$folderId]
        ]);

        $this->client->setDefer(true);
        $request = $this->service->files->create($fileMetadata);

        $media = new \Google\Http\MediaFileUpload(
            $this->client,
            $request,
            'application/octet-stream',
            null,
            true,
            $chunkSize
        );

        $media->setFileSize(filesize($localPath));

        $status = false;
        $handle = fopen($localPath, 'rb');

        while (!$status && !feof($handle)) {
            $chunk = fread($handle, $chunkSize);
            $status = $media->nextChunk($chunk);
        }

        fclose($handle);
        $this->client->setDefer(false);

        return [
            'id' => $status->id,
            'path' => $remotePath,
            'size' => $status->size,
            'action' => 'uploaded'
        ];
    }

    /**
     * Download file from Google Drive
     */
    public function downloadFile(string $fileId, string $localPath): bool
    {
        try {
            $response = $this->service->files->get($fileId, ['alt' => 'media']);

            $content = $response->getBody()->getContents();

            // Ensure directory exists
            $directory = dirname($localPath);
            if (!file_exists($directory)) {
                mkdir($directory, 0755, true);
            }

            file_put_contents($localPath, $content);

            Log::info("Downloaded from Google Drive: {$fileId} -> {$localPath}");

            return true;
        } catch (\Exception $e) {
            Log::error("Error downloading file: " . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Get file metadata
     */
    public function getFileMetadata(string $fileId): array
    {
        try {
            $file = $this->service->files->get($fileId, [
                'fields' => 'id, name, size, mimeType, createdTime, modifiedTime'
            ]);

            return [
                'id' => $file->id,
                'name' => $file->name,
                'size' => $file->size,
                'mimeType' => $file->mimeType,
                'createdTime' => $file->createdTime,
                'modifiedTime' => $file->modifiedTime,
            ];
        } catch (\Exception $e) {
            Log::error("Error getting file metadata: " . $e->getMessage());
            throw $e;
        }
    }

    /**
     * List files in a folder
     */
    public function listFilesInFolder(string $folderId = 'root', int $pageSize = 100): array
    {
        try {
            $results = $this->service->files->listFiles([
                'q' => "'{$folderId}' in parents and trashed = false",
                'fields' => 'files(id, name, size, mimeType)',
                'pageSize' => $pageSize
            ]);

            return $results->getFiles();
        } catch (\Exception $e) {
            Log::error("Error listing files: " . $e->getMessage());
            throw $e;
        }
    }
}
