<?php

namespace App\Http\Controllers;

use App\Models\Video;
use App\Traits\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Log;

class StreamingController extends Controller
{
    use ApiResponse;

    /**
     * Serve master playlist
     *
     * @param int $videoId
     * @return \Illuminate\Http\Response
     */
    public function masterPlaylist($videoId)
    {
        $video = Video::find($videoId);

        if (!$video) {
            return $this->notFoundResponse('Video not found');
        }

        if ($video->status !== 'completed') {
            return $this->errorResponse('Video is not ready for streaming', 400);
        }

        $masterPlaylistPath = 'videos/' . $videoId . '/hls/master.m3u8';

        if (!Storage::exists($masterPlaylistPath)) {
            return $this->notFoundResponse('Master playlist not found');
        }

        $content = Storage::get($masterPlaylistPath);

        return Response::make($content, 200, [
            'Content-Type' => 'application/vnd.apple.mpegurl',
            'Cache-Control' => 'no-cache',
            'Access-Control-Allow-Origin' => '*',
        ]);
    }

    /**
     * Serve quality-specific playlist
     *
     * @param int $videoId
     * @param string $quality
     * @return \Illuminate\Http\Response
     */
    public function qualityPlaylist($videoId, $quality)
    {
        $video = Video::find($videoId);

        if (!$video) {
            return $this->notFoundResponse('Video not found');
        }

        if ($video->status !== 'completed') {
            return $this->errorResponse('Video is not ready for streaming', 400);
        }

        // Validate quality
        $validQualities = ['2k', '1080p', '720p', '480p', '360p'];
        if (!in_array($quality, $validQualities)) {
            return $this->errorResponse('Invalid quality', 400);
        }

        $playlistPath = 'videos/' . $videoId . '/hls/' . $quality . '/playlist.m3u8';

        if (!Storage::exists($playlistPath)) {
            return $this->notFoundResponse('Playlist not found for this quality');
        }

        $content = Storage::get($playlistPath);

        return Response::make($content, 200, [
            'Content-Type' => 'application/vnd.apple.mpegurl',
            'Cache-Control' => 'no-cache',
            'Access-Control-Allow-Origin' => '*',
        ]);
    }

    /**
     * Serve video segment
     *
     * @param int $videoId
     * @param string $quality
     * @param string $segment
     * @return \Illuminate\Http\Response
     */
    public function segment($videoId, $quality, $segment)
    {
        $video = Video::find($videoId);

        if (!$video) {
            return $this->notFoundResponse('Video not found');
        }

        if ($video->status !== 'completed') {
            return $this->errorResponse('Video is not ready for streaming', 400);
        }

        // Validate quality
        $validQualities = ['2k', '1080p', '720p', '480p', '360p'];
        if (!in_array($quality, $validQualities)) {
            return $this->errorResponse('Invalid quality', 400);
        }

        // Validate segment filename
        if (!preg_match('/^segment_\d{3}\.ts$/', $segment)) {
            return $this->errorResponse('Invalid segment filename', 400);
        }

        $segmentPath = 'videos/' . $videoId . '/hls/' . $quality . '/' . $segment;

        if (!Storage::exists($segmentPath)) {
            return $this->notFoundResponse('Segment not found');
        }

        $content = Storage::get($segmentPath);

        return Response::make($content, 200, [
            'Content-Type' => 'video/MP2T',
            'Cache-Control' => 'max-age=86400', // Cache segments for 1 day
            'Access-Control-Allow-Origin' => '*',
        ]);
    }

    /**
     * Get video stream information
     *
     * @param int $videoId
     * @return \Illuminate\Http\JsonResponse
     */
    public function streamInfo($videoId)
    {
        $video = Video::find($videoId);

        if (!$video) {
            return $this->notFoundResponse('Video not found');
        }

        if ($video->status !== 'completed') {
            return $this->errorResponse('Video is not ready for streaming', 400);
        }

        // Check available qualities
        $availableQualities = [];
        $possibleQualities = ['2k', '1080p', '720p', '480p', '360p'];

        foreach ($possibleQualities as $quality) {
            $playlistPath = 'videos/' . $videoId . '/hls/' . $quality . '/playlist.m3u8';
            if (Storage::exists($playlistPath)) {
                $availableQualities[] = [
                    'name' => $quality,
                    'playlist_url' => '/api/stream/' . $videoId . '/' . $quality . '/playlist.m3u8',
                ];
            }
        }

        return $this->successResponse([
            'video_id' => $video->id,
            'title' => $video->title,
            'duration' => $video->duration,
            'resolution' => $video->resolution,
            'master_playlist_url' => '/api/stream/' . $videoId . '/master.m3u8',
            'available_qualities' => $availableQualities,
            'thumbnail_url' => $video->thumbnail ? Storage::url($video->thumbnail) : null,
        ]);
    }

    /**
     * Get thumbnail
     *
     * @param int $videoId
     * @return \Illuminate\Http\Response
     */
    public function thumbnail($videoId)
    {
        $video = Video::find($videoId);

        if (!$video || !$video->thumbnail) {
            // Return default thumbnail
            return $this->defaultThumbnail();
        }

        if (!Storage::exists($video->thumbnail)) {
            return $this->defaultThumbnail();
        }

        $content = Storage::get($video->thumbnail);
        $mimeType = Storage::mimeType($video->thumbnail) ?? 'image/jpeg';

        return Response::make($content, 200, [
            'Content-Type' => $mimeType,
            'Cache-Control' => 'max-age=86400',
            'Access-Control-Allow-Origin' => '*',
        ]);
    }

    /**
     * Return default thumbnail
     *
     * @return \Illuminate\Http\Response
     */
    protected function defaultThumbnail()
    {
        // Create a simple default thumbnail
        $width = 640;
        $height = 360;
        
        // Create image
        $image = imagecreatetruecolor($width, $height);
        
        // Set background color
        $bg = imagecolorallocate($image, 45, 45, 45);
        imagefill($image, 0, 0, $bg);
        
        // Add text
        $textColor = imagecolorallocate($image, 255, 255, 255);
        $text = 'No Thumbnail';
        $fontSize = 5;
        $x = ($width - (strlen($text) * imagefontwidth($fontSize))) / 2;
        $y = ($height - imagefontheight($fontSize)) / 2;
        imagestring($image, $fontSize, $x, $y, $text, $textColor);
        
        // Output image
        ob_start();
        imagejpeg($image, null, 75);
        $content = ob_get_clean();
        imagedestroy($image);

        return Response::make($content, 200, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'max-age=86400',
            'Access-Control-Allow-Origin' => '*',
        ]);
    }
}