<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\VideoController;
use App\Http\Controllers\UploadController;
use App\Http\Controllers\StreamingController;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
*/

// Video Management APIs (No Auth Required)
Route::prefix('videos')->group(function () {
    Route::get('/', [VideoController::class, 'index']);
    Route::post('/', [VideoController::class, 'store']);
    Route::get('/{id}', [VideoController::class, 'show']);
    Route::put('/{id}', [VideoController::class, 'update']);
    Route::delete('/{id}', [VideoController::class, 'destroy']);
    Route::get('/{id}/status', [VideoController::class, 'status']);
    Route::get('/status/{status}', [VideoController::class, 'byStatus']);
});

// Upload APIs
Route::prefix('upload')->group(function () {
    Route::post('/init', [UploadController::class, 'initiate']);
    Route::post('/chunk', [UploadController::class, 'uploadChunk']);
    Route::post('/complete', [UploadController::class, 'complete']);
    Route::get('/progress/{sessionId}', [UploadController::class, 'progress']);
    Route::delete('/cancel/{sessionId}', [UploadController::class, 'cancel']);
    Route::post('/resume/{sessionId}', [UploadController::class, 'resume']);
});

// Streaming APIs
Route::prefix('stream')->group(function () {
    Route::get('/{videoId}/master.m3u8', [StreamingController::class, 'masterPlaylist']);
    Route::get('/{videoId}/{quality}/playlist.m3u8', [StreamingController::class, 'qualityPlaylist']);
    Route::get('/{videoId}/{quality}/{segment}', [StreamingController::class, 'segment']);
    Route::get('/{videoId}/info', [StreamingController::class, 'streamInfo']);
    Route::get('/{videoId}/thumbnail', [StreamingController::class, 'thumbnail']);
});

// Health check
Route::get('/health', function () {
    return response()->json([
        'status' => 'success',
        'message' => 'API is running',
        'timestamp' => now()
    ]);
});