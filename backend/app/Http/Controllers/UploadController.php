<?php

namespace App\Http\Controllers;

use App\Models\Video;
use App\Models\UploadSession;
use App\Models\VideoChunk;
use App\Traits\ApiResponse;
use App\Jobs\MergeChunksJob;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class UploadController extends Controller
{
    use ApiResponse;

    /**
     * Initialize upload session
     * 
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function initiate(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'filename' => 'required|string|max:255',
            'fileSize' => 'required|integer|min:1|max:5368709120', // Max 5GB
            'chunkSize' => 'required|integer|min:1048576|max:10485760', // 1MB - 10MB per chunk
            'totalChunks' => 'required|integer|min:1',
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return $this->validationErrorResponse($validator->errors());
        }

        DB::beginTransaction();
        try {
            // Create video record
            $video = Video::create([
                'title' => $request->title,
                'description' => $request->description,
                'original_filename' => $request->filename,
                'file_size' => $request->fileSize,
                'status' => 'pending',
            ]);

            // Create upload session
            $uploadSession = UploadSession::create([
                'session_id' => Str::uuid()->toString(),
                'video_id' => $video->id,
                'filename' => $request->filename,
                'file_size' => $request->fileSize,
                'chunk_size' => $request->chunkSize,
                'total_chunks' => $request->totalChunks,
                'uploaded_chunks' => 0,
                'status' => 'uploading',
                'expires_at' => now()->addHours(24),
            ]);

            DB::commit();

            return $this->successResponse([
                'sessionId' => $uploadSession->session_id,
                'videoId' => $video->id,
                'chunkSize' => $uploadSession->chunk_size,
                'totalChunks' => $uploadSession->total_chunks,
                'expiresAt' => $uploadSession->expires_at,
            ], 'Upload session initialized successfully');

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Failed to initialize upload session: ' . $e->getMessage());
            return $this->errorResponse('Failed to initialize upload session', 500);
        }
    }

    /**
     * Upload a chunk
     * 
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function uploadChunk(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'sessionId' => 'required|string|exists:upload_sessions,session_id',
            'chunkNumber' => 'required|integer|min:0',
            'chunk' => 'required|file',
            'checksum' => 'nullable|string', // Optional MD5 checksum for verification
        ]);

        if ($validator->fails()) {
            return $this->validationErrorResponse($validator->errors());
        }

        $uploadSession = UploadSession::where('session_id', $request->sessionId)->first();

        // Check if session is valid
        if ($uploadSession->isExpired()) {
            return $this->errorResponse('Upload session has expired', 400);
        }

        if ($uploadSession->isCompleted()) {
            return $this->errorResponse('Upload session is already completed', 400);
        }

        // Validate chunk number
        if ($request->chunkNumber >= $uploadSession->total_chunks) {
            return $this->errorResponse('Invalid chunk number', 400);
        }

        // Check if chunk already exists
        $existingChunk = VideoChunk::where('upload_session_id', $uploadSession->id)
            ->where('chunk_number', $request->chunkNumber)
            ->first();

        if ($existingChunk) {
            return $this->successResponse([
                'chunkNumber' => $request->chunkNumber,
                'uploaded' => true,
                'message' => 'Chunk already uploaded',
            ]);
        }

        DB::beginTransaction();
        try {
            // Store chunk file
            $chunkFile = $request->file('chunk');
            $chunkPath = 'temp/chunks/' . $uploadSession->session_id . '/chunk_' . $request->chunkNumber;
            
            // Verify checksum if provided
            if ($request->has('checksum')) {
                $actualChecksum = md5_file($chunkFile->getPathname());
                if ($actualChecksum !== $request->checksum) {
                    throw new \Exception('Checksum verification failed');
                }
            }

            // Store the chunk
            $path = Storage::put($chunkPath, file_get_contents($chunkFile->getPathname()));
            
            if (!$path) {
                $path = $chunkPath;
                Storage::put($chunkPath, file_get_contents($chunkFile->getPathname()));
            }

            // Create chunk record
            VideoChunk::create([
                'upload_session_id' => $uploadSession->id,
                'chunk_number' => $request->chunkNumber,
                'chunk_path' => $chunkPath,
                'chunk_size' => $chunkFile->getSize(),
            ]);

            // Update uploaded chunks count
            $uploadedChunks = VideoChunk::where('upload_session_id', $uploadSession->id)->count();
            $uploadSession->update([
                'uploaded_chunks' => $uploadedChunks,
                'status' => $uploadedChunks === $uploadSession->total_chunks ? 'completed' : 'uploading',
            ]);

            // Update video processing progress
            $progress = ($uploadedChunks / $uploadSession->total_chunks) * 30; // Upload is 30% of total progress
            $uploadSession->video->update(['processing_progress' => round($progress)]);

            DB::commit();

            return $this->successResponse([
                'chunkNumber' => $request->chunkNumber,
                'uploadedChunks' => $uploadedChunks,
                'totalChunks' => $uploadSession->total_chunks,
                'progress' => round(($uploadedChunks / $uploadSession->total_chunks) * 100, 2),
                'isComplete' => $uploadedChunks === $uploadSession->total_chunks,
            ], 'Chunk uploaded successfully');

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Failed to upload chunk: ' . $e->getMessage());
            return $this->errorResponse('Failed to upload chunk: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Complete upload and start processing
     * 
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function complete(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'sessionId' => 'required|string|exists:upload_sessions,session_id',
        ]);

        if ($validator->fails()) {
            return $this->validationErrorResponse($validator->errors());
        }

        $uploadSession = UploadSession::where('session_id', $request->sessionId)
            ->with(['video', 'chunks'])
            ->first();

        // Verify all chunks are uploaded
        if ($uploadSession->uploaded_chunks !== $uploadSession->total_chunks) {
            return $this->errorResponse(
                'Not all chunks have been uploaded. Uploaded: ' . 
                $uploadSession->uploaded_chunks . '/' . $uploadSession->total_chunks,
                400
            );
        }

        // Check if already processing
        if ($uploadSession->video->status === 'processing') {
            return $this->successResponse([
                'videoId' => $uploadSession->video->id,
                'status' => 'processing',
                'message' => 'Video is already being processed',
            ]);
        }

        DB::beginTransaction();
        try {
            // Mark upload session as completed
            $uploadSession->markAsCompleted();

            // Update video status
            $uploadSession->video->update([
                'status' => 'processing',
                'processing_started_at' => now(),
                'processing_progress' => 30, // Upload complete = 30%
            ]);

            // Dispatch job to merge chunks and process video
            MergeChunksJob::dispatch($uploadSession->video->id, $uploadSession->id)
                ->onQueue('video-processing');

            DB::commit();

            return $this->successResponse([
                'videoId' => $uploadSession->video->id,
                'status' => 'processing',
                'message' => 'Upload completed successfully. Video processing has started.',
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Failed to complete upload: ' . $e->getMessage());
            return $this->errorResponse('Failed to complete upload', 500);
        }
    }

    /**
     * Get upload progress
     * 
     * @param string $sessionId
     * @return \Illuminate\Http\JsonResponse
     */
    public function progress($sessionId)
    {
        $uploadSession = UploadSession::where('session_id', $sessionId)
            ->with('video')
            ->first();

        if (!$uploadSession) {
            return $this->notFoundResponse('Upload session not found');
        }

        $uploadProgress = $uploadSession->upload_progress;
        $processingProgress = $uploadSession->video->processing_progress ?? 0;

        return $this->successResponse([
            'sessionId' => $uploadSession->session_id,
            'videoId' => $uploadSession->video_id,
            'uploadProgress' => $uploadProgress,
            'uploadedChunks' => $uploadSession->uploaded_chunks,
            'totalChunks' => $uploadSession->total_chunks,
            'processingProgress' => $processingProgress,
            'status' => $uploadSession->status,
            'videoStatus' => $uploadSession->video->status,
            'isExpired' => $uploadSession->isExpired(),
            'expiresAt' => $uploadSession->expires_at,
            'hlsReady' => $uploadSession->video->status === 'completed' && !empty($uploadSession->video->hls_path),
        ]);
    }

    /**
     * Cancel upload session
     * 
     * @param string $sessionId
     * @return \Illuminate\Http\JsonResponse
     */
    public function cancel($sessionId)
    {
        $uploadSession = UploadSession::where('session_id', $sessionId)
            ->with(['video', 'chunks'])
            ->first();

        if (!$uploadSession) {
            return $this->notFoundResponse('Upload session not found');
        }

        if ($uploadSession->isCompleted()) {
            return $this->errorResponse('Cannot cancel completed upload session', 400);
        }

        DB::beginTransaction();
        try {
            // Delete chunk files
            foreach ($uploadSession->chunks as $chunk) {
                Storage::delete($chunk->chunk_path);
            }

            // Delete chunk directory
            Storage::deleteDirectory('temp/chunks/' . $uploadSession->session_id);

            // Delete chunks records
            $uploadSession->chunks()->delete();

            // Update upload session
            $uploadSession->update(['status' => 'failed']);

            // Update or delete video
            if ($uploadSession->video) {
                if ($uploadSession->video->status === 'pending') {
                    // Delete video if it was never processed
                    $uploadSession->video->delete();
                } else {
                    // Mark as failed if processing had started
                    $uploadSession->video->update([
                        'status' => 'failed',
                        'processing_error' => 'Upload cancelled by user',
                    ]);
                }
            }

            DB::commit();

            return $this->successResponse(null, 'Upload session cancelled successfully');

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Failed to cancel upload session: ' . $e->getMessage());
            return $this->errorResponse('Failed to cancel upload session', 500);
        }
    }

    /**
     * Resume upload session
     * 
     * @param string $sessionId
     * @return \Illuminate\Http\JsonResponse
     */
    public function resume($sessionId)
    {
        $uploadSession = UploadSession::where('session_id', $sessionId)
            ->with(['chunks'])
            ->first();

        if (!$uploadSession) {
            return $this->notFoundResponse('Upload session not found');
        }

        if ($uploadSession->isExpired()) {
            return $this->errorResponse('Upload session has expired', 400);
        }

        if ($uploadSession->isCompleted()) {
            return $this->errorResponse('Upload session is already completed', 400);
        }

        // Get list of uploaded chunk numbers
        $uploadedChunkNumbers = $uploadSession->chunks->pluck('chunk_number')->toArray();
        
        // Find missing chunks
        $missingChunks = [];
        for ($i = 0; $i < $uploadSession->total_chunks; $i++) {
            if (!in_array($i, $uploadedChunkNumbers)) {
                $missingChunks[] = $i;
            }
        }

        return $this->successResponse([
            'sessionId' => $uploadSession->session_id,
            'videoId' => $uploadSession->video_id,
            'uploadedChunks' => $uploadedChunkNumbers,
            'missingChunks' => $missingChunks,
            'totalChunks' => $uploadSession->total_chunks,
            'progress' => $uploadSession->upload_progress,
            'expiresAt' => $uploadSession->expires_at,
        ], 'Upload session resumed');
    }
}