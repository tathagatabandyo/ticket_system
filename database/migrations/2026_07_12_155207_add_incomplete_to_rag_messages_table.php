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
        Schema::table('rag_messages', function (Blueprint $table) {
            $table->boolean('incomplete')->default(false)->after('sources');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('rag_messages', function (Blueprint $table) {
            $table->dropColumn('incomplete');
        });
    }
};
