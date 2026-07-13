<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RagChunk extends Model
{
    protected $fillable = [
        'rag_document_id',
        'rag_agent_id',
        'content',
        'chunk_index',
        'metadata',
        'embedding',
    ];

    protected $casts = [
        'chunk_index' => 'integer',
        'metadata'    => 'array',
        'embedding'   => 'array',
    ];

    public function document(): BelongsTo
    {
        return $this->belongsTo(RagDocument::class, 'rag_document_id');
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(RagAgent::class, 'rag_agent_id');
    }
}
