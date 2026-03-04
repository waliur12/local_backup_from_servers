<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MediaDownload extends Model
{
    protected $fillable = [
        'entity_type',
        'entity_id',
        'field_name',
        'is_downloaded',
        'downloaded_at',
        'file_size',
        'attempts',
        'last_error',
    ];

    protected $casts = [
        'is_downloaded' => 'boolean',
        'downloaded_at' => 'datetime',
        'file_size' => 'integer',
        'attempts' => 'integer',
    ];

    /**
     * Scope to get pending downloads
     */
    public function scopePending($query)
    {
        return $query->where('is_downloaded', false);
    }

    /**
     * Scope to filter by entity type
     */
    public function scopeForEntity($query, string $entityType)
    {
        return $query->where('entity_type', $entityType);
    }

    /**
     * Scope to get failed downloads (multiple attempts)
     */
    public function scopeFailed($query, int $maxAttempts = 3)
    {
        return $query->where('is_downloaded', false)
                     ->where('attempts', '>=', $maxAttempts);
    }

    /**
     * Mark as downloaded
     */
    public function markAsDownloaded(int $fileSize): bool
    {
        return $this->update([
            'is_downloaded' => true,
            'downloaded_at' => now(),
            'file_size' => $fileSize,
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