<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RagMessage extends Model
{
    protected $fillable = [
        'rag_agent_id',
        'role',
        'content',
        'sources',
    ];

    protected function casts(): array
    {
        return [
            'sources' => 'array',
        ];
    }
}
