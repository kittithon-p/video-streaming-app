<?php

namespace App\Jobs;

use App\Models\Video;
use FFMpeg\FFMpeg;
use FFMpeg\Format\Video\X264;
use FFMpeg\FFProbe;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;

class ProcessVideoJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected $videoId;

    /**
     * The number of times the job may be attempted.
     *
     * @var int
     */
    public $tries = 3;

    /**
     * The number of seconds the job can run before timing out.
     *
     * @var int
     */
    public $timeout = 7200; // 2 hours

    /**
     * Create a new job instance.
     *
     * @param int $videoId
     * @return void
     */
    public function __construct($videoId)
    {
        $this->videoId = $videoId;
    }

    /**
     * Execute the job.
     *
     * @return void
     */
    public function handle()
    {
        $video = Video::find($this->videoId);

        if (!$video) {
            Log::error('Video not found', ['video_id' => $this->videoId]);
            return;
        }

        try {
            $video->update(['processing_progress' => 65]);

            $inputPath = storage_path('app/' . $video->video_path);
            
            if (!file_exists($inputPath)) {
                throw new \Exception('Video file not found: ' . $video->video_path);
            }

            // Get video information using FFProbe
            $ffprobe = FFProbe::create([
                'ffmpeg.binaries'  => '/usr/bin/ffmpeg',
                'ffprobe.binaries' => '/usr/bin/ffprobe',
            ]);

            $videoInfo = $ffprobe->streams($inputPath)
                ->videos()
                ->first();

            if (!$videoInfo) {
                throw new \Exception('Could not read video information');
            }

            // Get video dimensions and duration
            $width = $videoInfo->get('width');
            $height = $videoInfo->get('height');
            $duration = $ffprobe->format($inputPath)->get('duration');

            // Update video metadata
            $video->update([
                'resolution' => $width . 'x' . $height,
                'duration' => round($duration),
                'processing_progress' => 70,
            ]);

            Log::info('Video information', [
                'video_id' => $video->id,
                'resolution' => $width . 'x' . $height,
                'duration' => $duration,
            ]);

            // Define quality variants
            $qualities = $this->getQualityVariants($width, $height);

            // Create HLS output directory
            $hlsDir = 'videos/' . $video->id . '/hls';
            Storage::makeDirectory($hlsDir);

            // Process each quality variant
            $processedQualities = [];
            $totalQualities = count($qualities);
            $qualityIndex = 0;

            foreach ($qualities as $quality) {
                $qualityIndex++;
                Log::info('Processing quality variant', [
                    'video_id' => $video->id,
                    'quality' => $quality['name'],
                ]);

                // Update progress (70% to 95% for processing)
                $processingProgress = 70 + (($qualityIndex / $totalQualities) * 25);
                $video->update(['processing_progress' => round($processingProgress)]);

                $outputDir = $hlsDir . '/' . $quality['name'];
                Storage::makeDirectory($outputDir);

                $playlistPath = storage_path('app/' . $outputDir . '/playlist.m3u8');
                $segmentPath = storage_path('app/' . $outputDir . '/segment_%03d.ts');

                // Build FFmpeg command
                $command = $this->buildFFmpegCommand(
                    $inputPath,
                    $playlistPath,
                    $segmentPath,
                    $quality
                );

                Log::info('Executing FFmpeg command', [
                    'video_id' => $video->id,
                    'command' => $command,
                ]);

                // Execute FFmpeg command
                $output = [];
                $returnCode = 0;
                exec($command . ' 2>&1', $output, $returnCode);

                if ($returnCode !== 0) {
                    throw new \Exception('FFmpeg failed for quality ' . $quality['name'] . ': ' . implode("\n", $output));
                }

                $processedQualities[] = $quality['name'];
            }

            // Generate master playlist
            $masterPlaylistPath = $hlsDir . '/master.m3u8';
            $this->generateMasterPlaylist($video->id, $processedQualities, $qualities);

            // Generate thumbnail
            $this->generateThumbnail($inputPath, $video->id);

            // Update video status
            $video->update([
                'hls_path' => $masterPlaylistPath,
                'status' => 'completed',
                'processing_progress' => 100,
                'processing_completed_at' => now(),
            ]);

            Log::info('Video processing completed', [
                'video_id' => $video->id,
                'qualities' => $processedQualities,
            ]);

        } catch (\Exception $e) {
            Log::error('Video processing failed', [
                'video_id' => $video->id,
                'error' => $e->getMessage(),
            ]);

            $video->update([
                'status' => 'failed',
                'processing_error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    /**
     * Get quality variants based on original resolution
     *
     * @param int $width
     * @param int $height
     * @return array
     */
    protected function getQualityVariants($width, $height)
    {
        $qualities = [];
        
        // Define all possible qualities
        $allQualities = [
            '2k' => ['width' => 2560, 'height' => 1440, 'bitrate' => '6000k', 'name' => '2k'],
            '1080p' => ['width' => 1920, 'height' => 1080, 'bitrate' => '4500k', 'name' => '1080p'],
            '720p' => ['width' => 1280, 'height' => 720, 'bitrate' => '2500k', 'name' => '720p'],
            '480p' => ['width' => 854, 'height' => 480, 'bitrate' => '1000k', 'name' => '480p'],
            '360p' => ['width' => 640, 'height' => 360, 'bitrate' => '600k', 'name' => '360p'],
        ];

        // Only include qualities that are equal or lower than source
        foreach ($allQualities as $key => $quality) {
            if ($quality['width'] <= $width && $quality['height'] <= $height) {
                $qualities[] = $quality;
            }
        }

        // Always include at least 360p
        if (empty($qualities)) {
            $qualities[] = $allQualities['360p'];
        }

        return $qualities;
    }

    /**
     * Build FFmpeg command for HLS conversion
     *
     * @param string $inputPath
     * @param string $playlistPath
     * @param string $segmentPath
     * @param array $quality
     * @return string
     */
    protected function buildFFmpegCommand($inputPath, $playlistPath, $segmentPath, $quality)
    {
        $command = sprintf(
            'ffmpeg -i %s ' .
            '-vf "scale=%d:%d" ' .
            '-c:v libx264 -preset fast -crf 23 ' .
            '-c:a aac -b:a 128k -ar 44100 ' .
            '-b:v %s ' .
            '-f hls ' .
            '-hls_time 10 ' .
            '-hls_list_size 0 ' .
            '-hls_segment_filename %s ' .
            '%s',
            escapeshellarg($inputPath),
            $quality['width'],
            $quality['height'],
            $quality['bitrate'],
            escapeshellarg($segmentPath),
            escapeshellarg($playlistPath)
        );

        return $command;
    }

    /**
     * Generate master playlist
     *
     * @param int $videoId
     * @param array $qualities
     * @param array $qualityInfo
     * @return void
     */
    protected function generateMasterPlaylist($videoId, $qualities, $qualityInfo)
    {
        $masterContent = "#EXTM3U\n";
        $masterContent .= "#EXT-X-VERSION:3\n\n";

        foreach ($qualityInfo as $quality) {
            if (in_array($quality['name'], $qualities)) {
                $bandwidth = $this->calculateBandwidth($quality['bitrate']);
                $resolution = $quality['width'] . 'x' . $quality['height'];
                
                $masterContent .= sprintf(
                    "#EXT-X-STREAM-INF:BANDWIDTH=%d,RESOLUTION=%s,NAME=\"%s\"\n",
                    $bandwidth,
                    $resolution,
                    $quality['name']
                );
                $masterContent .= $quality['name'] . '/playlist.m3u8' . "\n";
            }
        }

        $masterPath = storage_path('app/videos/' . $videoId . '/hls/master.m3u8');
        file_put_contents($masterPath, $masterContent);
    }

    /**
     * Calculate bandwidth from bitrate string
     *
     * @param string $bitrate
     * @return int
     */
    protected function calculateBandwidth($bitrate)
    {
        // Convert bitrate string (e.g., '4500k') to bits per second
        $value = intval($bitrate);
        if (strpos($bitrate, 'k') !== false) {
            $value = $value * 1000 * 8; // Convert kilobits to bits
        }
        return $value;
    }

    /**
     * Generate thumbnail from video
     *
     * @param string $inputPath
     * @param int $videoId
     * @return void
     */
    protected function generateThumbnail($inputPath, $videoId)
    {
        try {
            $thumbnailDir = 'thumbnails/' . $videoId;
            Storage::makeDirectory($thumbnailDir);
            
            $thumbnailPath = storage_path('app/' . $thumbnailDir . '/thumbnail.jpg');
            
            // Extract frame at 5 seconds (or 0 if video is shorter)
            $command = sprintf(
                'ffmpeg -i %s -ss 00:00:05 -vframes 1 -vf "scale=640:-1" -y %s 2>&1',
                escapeshellarg($inputPath),
                escapeshellarg($thumbnailPath)
            );

            $output = [];
            $returnCode = 0;
            exec($command, $output, $returnCode);

            if ($returnCode === 0 && file_exists($thumbnailPath)) {
                $video = Video::find($videoId);
                if ($video) {
                    $video->update(['thumbnail' => $thumbnailDir . '/thumbnail.jpg']);
                }
            }
        } catch (\Exception $e) {
            Log::warning('Failed to generate thumbnail', [
                'video_id' => $videoId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Handle a job failure
     *
     * @param \Throwable $exception
     * @return void
     */
    public function failed(\Throwable $exception)
    {
        Log::error('ProcessVideoJob failed', [
            'video_id' => $this->videoId,
            'error' => $exception->getMessage(),
        ]);

        $video = Video::find($this->videoId);
        if ($video) {
            $video->update([
                'status' => 'failed',
                'processing_error' => 'Processing failed: ' . $exception->getMessage(),
            ]);
        }
    }
}