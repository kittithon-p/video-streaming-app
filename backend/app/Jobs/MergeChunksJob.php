<?php

namespace App\Jobs;

use App\Models\Video;
use App\Models\UploadSession;
use App\Models\VideoChunk;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;

class MergeChunksJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected $videoId;
    protected $uploadSessionId;

    /**
     * The number of times the job may be attempted.
     *
     * @var int
     */
    public $tries = 3;

    /**
     * The maximum number of unhandled exceptions to allow before failing.
     *
     * @var int
     */
    public $maxExceptions = 3;

    /**
     * The number of seconds the job can run before timing out.
     *
     * @var int
     */
    public $timeout = 3600; // 1 hour

    /**
     * Create a new job instance.
     *
     * @param int $videoId
     * @param int $uploadSessionId
     * @return void
     */
    public function __construct($videoId, $uploadSessionId)
    {
        $this->videoId = $videoId;
        $this->uploadSessionId = $uploadSessionId;
    }

    /**
     * Execute the job.
     *
     * @return void
     */
    public function handle()
    {
        $video = Video::find($this->videoId);
        $uploadSession = UploadSession::find($this->uploadSessionId);

        if (!$video || !$uploadSession) {
            Log::error('Video or upload session not found', [
                'video_id' => $this->videoId,
                'upload_session_id' => $this->uploadSessionId,
            ]);
            return;
        }

        try {
            // Update progress
            $video->update(['processing_progress' => 40]);

            // Get all chunks ordered by chunk number
            $chunks = VideoChunk::where('upload_session_id', $uploadSession->id)
                ->orderBy('chunk_number')
                ->get();

            // Create merged file path
            $mergedFileName = 'videos/' . $video->id . '/' . $uploadSession->filename;
            $tempMergedPath = 'temp/processing/' . $video->id . '_merged.tmp';

            // Ensure directory exists
            Storage::makeDirectory(dirname($mergedFileName));
            Storage::makeDirectory(dirname($tempMergedPath));

            // Create or open the temporary merged file
            $tempFile = storage_path('app/' . $tempMergedPath);
            $handle = fopen($tempFile, 'wb');

            if (!$handle) {
                throw new \Exception('Failed to create temporary file for merging');
            }

            // Merge chunks
            Log::info('Starting chunk merge', [
                'video_id' => $video->id,
                'total_chunks' => $chunks->count(),
            ]);

            $processedChunks = 0;
            foreach ($chunks as $chunk) {
                $chunkPath = storage_path('app/' . $chunk->chunk_path);
                
                if (!file_exists($chunkPath)) {
                    throw new \Exception('Chunk file not found: ' . $chunk->chunk_path);
                }

                $chunkContent = file_get_contents($chunkPath);
                if ($chunkContent === false) {
                    throw new \Exception('Failed to read chunk: ' . $chunk->chunk_path);
                }

                if (fwrite($handle, $chunkContent) === false) {
                    throw new \Exception('Failed to write chunk to merged file');
                }

                $processedChunks++;
                
                // Update progress (40% to 60% for merging)
                $mergeProgress = 40 + (($processedChunks / $chunks->count()) * 20);
                $video->update(['processing_progress' => round($mergeProgress)]);

                // Free memory
                unset($chunkContent);
            }

            fclose($handle);

            // Move merged file to final location
            $finalPath = storage_path('app/' . $mergedFileName);
            if (!rename($tempFile, $finalPath)) {
                throw new \Exception('Failed to move merged file to final location');
            }

            // Update video record
            $video->update([
                'video_path' => $mergedFileName,
                'processing_progress' => 60,
            ]);

            // Clean up chunks
            Log::info('Cleaning up chunks', ['video_id' => $video->id]);
            foreach ($chunks as $chunk) {
                Storage::delete($chunk->chunk_path);
            }
            Storage::deleteDirectory('temp/chunks/' . $uploadSession->session_id);

            // Delete chunk records
            $chunks->each->delete();

            Log::info('Chunks merged successfully', [
                'video_id' => $video->id,
                'file_path' => $mergedFileName,
            ]);

            // Dispatch video processing job
            ProcessVideoJob::dispatch($video->id)
                ->onQueue('video-processing');

        } catch (\Exception $e) {
            Log::error('Failed to merge chunks', [
                'video_id' => $video->id,
                'error' => $e->getMessage(),
            ]);

            $video->update([
                'status' => 'failed',
                'processing_error' => 'Failed to merge chunks: ' . $e->getMessage(),
            ]);

            // Clean up on failure
            if (isset($handle) && is_resource($handle)) {
                fclose($handle);
            }
            
            if (isset($tempFile) && file_exists($tempFile)) {
                unlink($tempFile);
            }

            throw $e;
        }
    }

    /**
     * Handle a job failure.
     *
     * @param \Throwable $exception
     * @return void
     */
    public function failed(\Throwable $exception)
    {
        Log::error('MergeChunksJob failed', [
            'video_id' => $this->videoId,
            'upload_session_id' => $this->uploadSessionId,
            'error' => $exception->getMessage(),
        ]);

        $video = Video::find($this->videoId);
        if ($video) {
            $video->update([
                'status' => 'failed',
                'processing_error' => 'Job failed: ' . $exception->getMessage(),
            ]);
        }
    }
}