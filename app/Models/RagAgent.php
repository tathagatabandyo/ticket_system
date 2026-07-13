<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RagAgent extends Model
{
    protected $fillable = [
        'user_id',
        'name',
        'description',
        'model',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(RagDocument::class);
    }

    public function chunks(): HasMany
    {
        return $this->hasMany(RagChunk::class);
    }
}
