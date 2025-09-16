<?php

namespace App\Http\Controllers;

use App\Models\Video;
use App\Traits\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

class VideoController extends Controller
{
    use ApiResponse;
    /**
     * Display a listing of videos
     */
    public function index(Request $request)
    {
        $query = Video::query();
        
        // Filter by status
        if ($request->has('status')) {
            $query->where('status', $request->status);
        }
        
        // Search by title
        if ($request->has('search')) {
            $query->where('title', 'like', '%' . $request->search . '%');
        }
        
        // Sort
        $sortBy = $request->get('sort_by', 'created_at');
        $sortOrder = $request->get('sort_order', 'desc');
        $query->orderBy($sortBy, $sortOrder);
        
        // Pagination
        $perPage = $request->get('per_page', 12);
        $videos = $query->paginate($perPage);
        
        return $this->successResponse($videos);
    }

    /**
     * Store a newly created video
     */
    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return $this->validationErrorResponse($validator->errors());
        }

        $video = Video::create([
            'title' => $request->title,
            'description' => $request->description,
            'original_filename' => $request->get('original_filename', ''),
            'status' => 'pending',
        ]);

        return $this->successResponse($video, 'Video created successfully', 201);
    }

    /**
     * Display the specified video
     */
    public function show($id)
    {
        $video = Video::find($id);
        
        if (!$video) {
            return response()->json([
                'status' => 'error',
                'message' => 'Video not found'
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $video
        ]);
    }

    /**
     * Update the specified video
     */
    public function update(Request $request, $id)
    {
        $video = Video::find($id);
        
        if (!$video) {
            return response()->json([
                'status' => 'error',
                'message' => 'Video not found'
            ], 404);
        }

        $validator = Validator::make($request->all(), [
            'title' => 'sometimes|required|string|max:255',
            'description' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], 422);
        }

        $video->update($request->only(['title', 'description']));

        return response()->json([
            'status' => 'success',
            'message' => 'Video updated successfully',
            'data' => $video
        ]);
    }

    /**
     * Remove the specified video
     */
    public function destroy($id)
    {
        $video = Video::find($id);
        
        if (!$video) {
            return response()->json([
                'status' => 'error',
                'message' => 'Video not found'
            ], 404);
        }

        try {
            // Delete video files
            if ($video->video_path) {
                Storage::delete($video->video_path);
            }
            
            // Delete HLS files
            if ($video->hls_path) {
                Storage::deleteDirectory(dirname($video->hls_path));
            }
            
            // Delete thumbnail
            if ($video->thumbnail) {
                Storage::delete($video->thumbnail);
            }
            
            // Delete database record
            $video->delete();

            return response()->json([
                'status' => 'success',
                'message' => 'Video deleted successfully'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to delete video',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get video processing status
     */
    public function status($id)
    {
        $video = Video::find($id);
        
        if (!$video) {
            return response()->json([
                'status' => 'error',
                'message' => 'Video not found'
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'id' => $video->id,
                'title' => $video->title,
                'processing_status' => $video->status,
                'processing_progress' => $video->processing_progress,
                'processing_error' => $video->processing_error,
                'processing_started_at' => $video->processing_started_at,
                'processing_completed_at' => $video->processing_completed_at,
                'hls_ready' => $video->status === 'completed' && !empty($video->hls_path),
            ]
        ]);
    }

    /**
     * Get all videos with specific status
     */
    public function byStatus($status)
    {
        $validStatuses = ['pending', 'processing', 'completed', 'failed'];
        
        if (!in_array($status, $validStatuses)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Invalid status. Must be one of: ' . implode(', ', $validStatuses)
            ], 400);
        }

        $videos = Video::where('status', $status)->get();

        return response()->json([
            'status' => 'success',
            'data' => $videos
        ]);
    }
}