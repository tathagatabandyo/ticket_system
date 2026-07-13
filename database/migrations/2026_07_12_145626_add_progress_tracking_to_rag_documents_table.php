<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('rag_documents', function (Blueprint $table) {
            $table->unsignedInteger('total_chunks')->nullable()->after('chunk_count');
            $table->unsignedInteger('chunks_processed')->default(0)->after('total_chunks');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('rag_documents', function (Blueprint $table) {
            $table->dropColumn(['total_chunks', 'chunks_processed']);
        });
    }
};
