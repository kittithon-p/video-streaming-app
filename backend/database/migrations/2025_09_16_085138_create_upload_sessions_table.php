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
        Schema::create('upload_sessions', function (Blueprint $table) {
            $table->id();
            $table->string('session_id')->unique();
            $table->foreignId('video_id')->nullable()->constrained('videos')->onDelete('cascade');
            $table->string('filename');
            $table->bigInteger('file_size');
            $table->integer('chunk_size');
            $table->integer('total_chunks');
            $table->integer('uploaded_chunks')->default(0);
            $table->enum('status', ['pending', 'uploading', 'completed', 'failed', 'expired'])->default('pending');
            $table->timestamp('expires_at');
            $table->timestamps();
            
            $table->index('session_id');
            $table->index('status');
            $table->index('expires_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('upload_sessions');
    }
};
