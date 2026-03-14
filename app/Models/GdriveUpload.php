<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GdriveUpload extends Model
{
    protected $fillable = [
        'media_download_id',
        'local_path',
        'encrypted_path',
        'gdrive_file_id',
        'gdrive_path',
        'encryption_iv',
        'original_size',
        'encrypted_size',
        'is_encrypted',
        'is_uploaded',
        'uploaded_at',
        'attempts',
        'last_error',
    ];

    protected $casts = [
        'is_encrypted' => 'boolean',
        'is_uploaded' => 'boolean',
        'uploaded_at' => 'datetime',
        'original_size' => 'integer',
        'encrypted_size' => 'integer',
        'attempts' => 'integer',
    ];

    /**
     * Relationship to MediaDownload
     */
    public function mediaDownload(): BelongsTo
    {
        return $this->belongsTo(MediaDownload::class);
    }

    /**
     * Scope to get pending uploads
     */
    public function scopePending($query)
    {
        return $query->where('is_uploaded', false);
    }

    /**
     * Scope to get files that need encryption
     */
    public function scopeNeedsEncryption($query)
    {
        return $query->where('is_encrypted', false)
            ->where('is_uploaded', false);
    }

    /**
     * Scope to get encrypted files ready for upload
     */
    public function scopeReadyForUpload($query)
    {
        return $query->where('is_encrypted', true)
            ->where('is_uploaded', false);
    }

    /**
     * Scope to get failed uploads
     */
    public function scopeFailed($query, int $maxAttempts = 3)
    {
        return $query->where('is_uploaded', false)
            ->where('attempts', '>=', $maxAttempts);
    }

    /**
     * Mark as encrypted
     */
    public function markAsEncrypted(string $encryptedPath, string $iv, int $encryptedSize): bool
    {
        return $this->update([
            'encrypted_path' => $encryptedPath,
            'encryption_iv' => $iv,
            'encrypted_size' => $encryptedSize,
            'is_encrypted' => true,
        ]);
    }

    /**
     * Mark as uploaded
     */
    public function markAsUploaded(string $gdriveFileId, string $gdrivePath): bool
    {
        return $this->update([
            'gdrive_file_id' => $gdriveFileId,
            'gdrive_path' => $gdrivePath,
            'is_uploaded' => true,
            'uploaded_at' => now(),
            'last_error' => null,
        ]);
    }

    /**
     * Record a failed attempt
     */
    public function recordFailure(string $error): bool
    {
        return $this->update([
            'attempts' => $this->attempts + 1,
            'last_error' => substr($error, 0, 255),
        ]);
    }
}
