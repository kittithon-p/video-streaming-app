<?php

namespace App\Jobs;

use App\Models\UploadSession;
use App\Models\VideoChunk;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;

class CleanupFailedUploadsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Execute the job.
     *
     * @return void
     */
    public function handle()
    {
        Log::info('Starting cleanup of failed/expired uploads');

        // Find expired upload sessions
        $expiredSessions = UploadSession::where('expires_at', '<', now())
            ->whereIn('status', ['pending', 'uploading'])
            ->get();

        foreach ($expiredSessions as $session) {
            Log::info('Cleaning up expired session', ['session_id' => $session->session_id]);

            // Delete chunks
            $chunks = VideoChunk::where('upload_session_id', $session->id)->get();
            foreach ($chunks as $chunk) {
                Storage::delete($chunk->chunk_path);
                $chunk->delete();
            }

            // Delete chunk directory
            Storage::deleteDirectory('temp/chunks/' . $session->session_id);

            // Update session status
            $session->update(['status' => 'expired']);

            // Update video status if still pending
            if ($session->video && $session->video->status === 'pending') {
                $session->video->update([
                    'status' => 'failed',
                    'processing_error' => 'Upload session expired',
                ]);
            }
        }

        // Clean up orphaned chunks (chunks without session)
        $orphanedChunks = VideoChunk::whereDoesntHave('uploadSession')->get();
        foreach ($orphanedChunks as $chunk) {
            Log::warning('Deleting orphaned chunk', ['chunk_id' => $chunk->id]);
            Storage::delete($chunk->chunk_path);
            $chunk->delete();
        }

        // Clean up old temporary files
        $tempDirs = Storage::directories('temp/chunks');
        foreach ($tempDirs as $dir) {
            $lastModified = Storage::lastModified($dir);
            // Delete if older than 48 hours
            if ($lastModified < now()->subHours(48)->timestamp) {
                Log::info('Deleting old temporary directory', ['dir' => $dir]);
                Storage::deleteDirectory($dir);
            }
        }

        Log::info('Cleanup completed', [
            'expired_sessions' => $expiredSessions->count(),
            'orphaned_chunks' => $orphanedChunks->count(),
        ]);
    }
}