<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $dims = (int) config('ai.rag.embedding_dimensions', 1024);

        Schema::create('rag_chunks', function (Blueprint $table) use ($dims) {
            $table->id();
            $table->foreignId('rag_document_id')->constrained()->cascadeOnDelete();
            $table->foreignId('rag_agent_id')->constrained()->cascadeOnDelete();
            $table->text('content');
            $table->unsignedInteger('chunk_index')->default(0);
            $table->jsonb('metadata')->nullable(); // {page, row, source, etc.}
            $table->vector('embedding', $dims);
            $table->timestamps();

            $table->index(['rag_agent_id', 'chunk_index']);
            $table->index(['rag_document_id']);
            $table->vectorIndex('embedding');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rag_chunks');
    }
};
