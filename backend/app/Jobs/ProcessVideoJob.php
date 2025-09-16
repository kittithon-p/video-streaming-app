<?php

namespace App\Jobs;

use App\Models\Video;
use Exception;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class ProcessVideoJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** @var int */
    protected int $videoId;

    /** จำนวนครั้ง retry */
    public int $tries = 3;

    /** timeout สูงสุดของงาน (วินาที) */
    public int $timeout = 7200; // 2 ชั่วโมง

    /** backoff ระหว่าง retry */
    public array $backoff = [10, 30, 60];

    public function __construct(int $videoId)
    {
        $this->videoId = $videoId;
    }

    public function handle(): void
    {
        $video = Video::find($this->videoId);

        if (! $video) {
            Log::error('Video not found', ['video_id' => $this->videoId]);
            return;
        }

        $disk = Storage::disk('local');

        try {
            $video->update(['processing_progress' => 65]);

            // path ไฟล์ต้นฉบับ (absolute)
            $inputAbs = $disk->path($video->video_path);
            if (! file_exists($inputAbs)) {
                throw new Exception('Video file not found: ' . $video->video_path);
            }

            // ดึงข้อมูลวิดีโอด้วย ffprobe (ตำแหน่งไบนารีจาก .env)
            $ffmpegBin  = env('FFMPEG_BINARIES', '/usr/bin/ffmpeg');
            $ffprobeBin = env('FFPROBE_BINARIES', '/usr/bin/ffprobe');

            $ffprobe = \FFMpeg\FFProbe::create([
                'ffmpeg.binaries'  => $ffmpegBin,
                'ffprobe.binaries' => $ffprobeBin,
            ]);

            $vStream = $ffprobe->streams($inputAbs)->videos()->first();
            if (! $vStream) {
                throw new Exception('Could not read video stream information');
            }

            $width    = (int) $vStream->get('width');
            $height   = (int) $vStream->get('height');
            $duration = (float) $ffprobe->format($inputAbs)->get('duration');

            $video->update([
                'resolution'           => $width . 'x' . $height,
                'duration'             => (int) round($duration),
                'processing_progress'  => 70,
            ]);

            Log::info('Video information', [
                'video_id'   => $video->id,
                'resolution' => $width . 'x' . $height,
                'duration'   => $duration,
            ]);

            // คุณภาพที่ต้องการประมวลผล (ดูจาก .env ถ้ามี)
            $qualities = $this->getQualityVariantsFromEnvOrSource($width, $height);
            $totalQualities = count($qualities);
            if ($totalQualities === 0) {
                throw new Exception('No quality variants resolved');
            }

            // เตรียมโฟลเดอร์ HLS (relative)
            $hlsRel = "videos/{$video->id}/hls";
            $disk->makeDirectory($hlsRel);

            $segmentTime = (int) env('HLS_SEGMENT_TIME', 10);

            // ประมวลผลทีละคุณภาพ
            $idx = 0;
            foreach ($qualities as $q) {
                $idx++;
                Log::info('Processing quality variant', [
                    'video_id' => $video->id,
                    'quality'  => $q['name'],
                ]);

                // อัปเดต progress (70% → 95%)
                $processingProgress = 70 + (($idx / $totalQualities) * 25);
                $video->update(['processing_progress' => (int) round($processingProgress)]);

                $outRel = "{$hlsRel}/{$q['name']}";
                $disk->makeDirectory($outRel);

                $playlistAbs = $disk->path("{$outRel}/playlist.m3u8");
                $segmentAbs  = $disk->path("{$outRel}/segment_%03d.ts");

                $cmd = sprintf(
                    '%s -i %s -vf "scale=%d:%d" -c:v libx264 -preset fast -crf 23 -c:a aac -b:a 128k -ar 44100 -b:v %s -f hls -hls_time %d -hls_list_size 0 -hls_segment_filename %s %s',
                    escapeshellarg($ffmpegBin),
                    escapeshellarg($inputAbs),
                    $q['width'],
                    $q['height'],
                    $q['bitrate'],
                    $segmentTime,
                    escapeshellarg($segmentAbs),
                    escapeshellarg($playlistAbs)
                );

                $output = [];
                $code   = 0;
                exec($cmd . ' 2>&1', $output, $code);

                if ($code !== 0) {
                    throw new Exception('FFmpeg failed for ' . $q['name'] . ': ' . implode("\n", $output));
                }
            }

            // เขียน master playlist (relative)
            $masterRel = "{$hlsRel}/master.m3u8";
            $disk->put($masterRel, $this->buildMasterM3U8($qualities));

            // gen thumbnail
            $this->generateThumbnailWithDisk($disk, $ffmpegBin, $inputAbs, $video->id);

            // อัปเดตผลลัพธ์
            $video->update([
                'hls_path'             => $masterRel,
                'status'               => 'completed',
                'processing_progress'  => 100,
                'processing_completed_at' => now(),
            ]);

            Log::info('Video processing completed', [
                'video_id'  => $video->id,
                'qualities' => array_column($qualities, 'name'),
            ]);
        } catch (Exception $e) {
            Log::error('Video processing failed', [
                'video_id' => $video->id ?? null,
                'error'    => $e->getMessage(),
            ]);

            $video?->update([
                'status'            => 'failed',
                'processing_error'  => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    /**
     * เลือกคุณภาพจาก .env (VIDEO_QUALITIES) ถ้ามี
     * และไม่เกินขนาดต้นฉบับ
     */
    protected function getQualityVariantsFromEnvOrSource(int $w, int $h): array
    {
        $map = [
            '2k'    => ['width'=>2560,'height'=>1440,'bitrate'=>'6000k','name'=>'2k'],
            '1080p' => ['width'=>1920,'height'=>1080,'bitrate'=>'4500k','name'=>'1080p'],
            '720p'  => ['width'=>1280,'height'=>720 ,'bitrate'=>'2500k','name'=>'720p'],
            '480p'  => ['width'=>854 ,'height'=>480 ,'bitrate'=>'1000k','name'=>'480p'],
            '360p'  => ['width'=>640 ,'height'=>360 ,'bitrate'=>'600k' ,'name'=>'360p'],
        ];

        $envList = trim((string) env('VIDEO_QUALITIES', ''));
        $want = $envList !== '' ? array_filter(array_map('trim', explode(',', $envList))) : [];

        $pool = $want ? array_intersect_key($map, array_flip($want)) : $map;

        $out = [];
        foreach ($pool as $q) {
            if ($q['width'] <= $w && $q['height'] <= $h) {
                $out[] = $q;
            }
        }

        if (! $out) {
            $out[] = $map['360p'];
        }

        return $out;
    }

    /**
     * สร้าง master.m3u8 ตามรายการคุณภาพ
     */
    protected function buildMasterM3U8(array $qualities): string
    {
        $buf = "#EXTM3U\n#EXT-X-VERSION:3\n\n";
        foreach ($qualities as $q) {
            $bandwidth = $this->calculateBandwidth($q['bitrate']);
            $buf .= sprintf(
                "#EXT-X-STREAM-INF:BANDWIDTH=%d,RESOLUTION=%dx%d,NAME=\"%s\"\n",
                $bandwidth,
                $q['width'],
                $q['height'],
                $q['name']
            );
            $buf .= $q['name'] . "/playlist.m3u8\n";
        }
        return $buf;
    }

    /**
     * แปลง bitrate เช่น '4500k' → bits per second (int)
     */
    protected function calculateBandwidth(string $bitrate): int
    {
        $n = (int) filter_var($bitrate, FILTER_SANITIZE_NUMBER_INT);
        if (str_contains($bitrate, 'k')) {
            return $n * 1000 * 8;
        }
        if (str_contains($bitrate, 'M') || str_contains($bitrate, 'm')) {
            return $n * 1000 * 1000 * 8;
        }
        // สมมติเป็น kbps ถ้าไม่มีหน่วย
        return $n * 1000 * 8;
    }

    /**
     * สร้าง thumbnail ด้วย ffmpeg และอัปเดต path ใน DB (relative)
     */
    protected function generateThumbnailWithDisk($disk, string $ffmpegBin, string $inputAbs, int $videoId): void
    {
        try {
            $thumbRel = "thumbnails/{$videoId}/thumbnail.jpg";
            $disk->makeDirectory(dirname($thumbRel));
            $thumbAbs = $disk->path($thumbRel);

            // ดึงเฟรมที่ 5 วินาที (หรือ 0 ถ้าไม่ถึง)
            $cmd = sprintf(
                '%s -i %s -ss 00:00:05 -vframes 1 -vf "scale=640:-1" -y %s',
                escapeshellarg($ffmpegBin),
                escapeshellarg($inputAbs),
                escapeshellarg($thumbAbs)
            );

            $out = [];
            $code = 0;
            exec($cmd . ' 2>&1', $out, $code);

            if ($code === 0 && file_exists($thumbAbs)) {
                Video::whereKey($videoId)->update(['thumbnail' => $thumbRel]);
            } else {
                Log::warning('Failed to generate thumbnail', [
                    'video_id' => $videoId,
                    'code'     => $code,
                    'output'   => implode("\n", $out),
                ]);
            }
        } catch (Exception $e) {
            Log::warning('Thumbnail generation exception', [
                'video_id' => $videoId,
                'error'    => $e->getMessage(),
            ]);
        }
    }

    /**
     * เมื่อ job fail ถาวร
     */
    public function failed(\Throwable $exception): void
    {
        Log::error('ProcessVideoJob failed', [
            'video_id' => $this->videoId,
            'error'    => $exception->getMessage(),
        ]);

        $video = Video::find($this->videoId);
        if ($video) {
            $video->update([
                'status'           => 'failed',
                'processing_error' => 'Processing failed: ' . $exception->getMessage(),
            ]);
        }
    }
}
