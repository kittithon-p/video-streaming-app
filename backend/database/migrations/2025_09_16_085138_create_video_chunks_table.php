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
        Schema::create('video_chunks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('upload_session_id')->constrained('upload_sessions')->onDelete('cascade');
            $table->integer('chunk_number');
            $table->string('chunk_path');
            $table->bigInteger('chunk_size');
            $table->timestamps();
            
            $table->unique(['upload_session_id', 'chunk_number']);
            $table->index('upload_session_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('video_chunks');
    }
};
