<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RagDocument extends Model
{
    protected $fillable = [
        'rag_agent_id',
        'user_id',
        'name',
        'file_path',
        'file_type',
        'size_bytes',
        'chunk_count',
        'total_chunks',
        'chunks_processed',
        'status',
        'error_message',
    ];

    protected $casts = [
        'size_bytes'       => 'integer',
        'chunk_count'      => 'integer',
        'total_chunks'     => 'integer',
        'chunks_processed' => 'integer',
    ];

    public function agent(): BelongsTo
    {
        return $this->belongsTo(RagAgent::class, 'rag_agent_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function chunks(): HasMany
    {
        return $this->hasMany(RagChunk::class);
    }

    /**
     * Human-readable file size.
     */
    public function getFormattedSizeAttribute(): string
    {
        $bytes = $this->size_bytes;

        if ($bytes < 1024) {
            return "{$bytes} B";
        } elseif ($bytes < 1048576) {
            return round($bytes / 1024, 1) . ' KB';
        }

        return round($bytes / 1048576, 1) . ' MB';
    }
}
