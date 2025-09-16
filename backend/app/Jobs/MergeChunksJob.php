<?php

namespace App\Jobs;

use App\Models\Video;
use App\Models\UploadSession;
use App\Models\VideoChunk;
use Exception;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class MergeChunksJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** @var int */
    protected int $videoId;

    /** @var int */
    protected int $uploadSessionId;

    /**
     * จำนวนครั้งสูงสุดที่ job จะลองรันใหม่อัตโนมัติ
     * @var int
     */
    public $tries = 3;

    /**
     * เวลาสูงสุดที่ job สามารถรันได้ (วินาที)
     * @var int
     */
    public $timeout = 3600; // 1 ชั่วโมง

    /**
     * backoff ระหว่างการ retry แต่ละครั้ง (วินาที)
     * @var array<int>
     */
    public $backoff = [10, 30, 60];

    /**
     * ใช้ Queue Middleware กันงานซ้ำ (ต่อ session เดียวกัน)
     */
    public function middleware(): array
    {
        // กุญแจ lock แยกตาม uploadSessionId; หมดอายุ lock ใน 30 นาที
        return [
            (new WithoutOverlapping('merge:' . $this->uploadSessionId))->expireAfter(1800),
        ];
    }

    /**
     * @param  int  $videoId
     * @param  int  $uploadSessionId
     */
    public function __construct(int $videoId, int $uploadSessionId)
    {
        $this->videoId = $videoId;
        $this->uploadSessionId = $uploadSessionId;
    }

    public function handle(): void
    {
        $video = Video::find($this->videoId);
        $uploadSession = UploadSession::find($this->uploadSessionId);

        if (! $video || ! $uploadSession) {
            Log::error('Video or upload session not found', [
                'video_id' => $this->videoId,
                'upload_session_id' => $this->uploadSessionId,
            ]);
            return;
        }

        // อัปเดตสถานะเริ่ม merge
        $video->update(['processing_progress' => 40]);

        // ดึงชิ้นส่วนทั้งหมดและเช็คความครบ
        $chunks = VideoChunk::where('upload_session_id', $uploadSession->id)
            ->orderBy('chunk_number')
            ->get();

        $total = $chunks->count();
        if ($total === 0) {
            $this->failWithMessage($video, 'No chunks found for session ' . $uploadSession->id);
            return;
        }

        // ถ้ามีฟิลด์ total_chunks ใน sessions ให้ตรวจเทียบก่อนรวม
        if (! empty($uploadSession->total_chunks) && $total < (int) $uploadSession->total_chunks) {
            $this->failWithMessage($video, "Chunks incomplete: {$total}/{$uploadSession->total_chunks}");
            return;
        }

        $disk = Storage::disk('local');

        // path แบบ relative ใน disk (เก็บใน DB ควรเป็น relative เสมอ)
        $mergedRelPath = "videos/{$video->id}/{$uploadSession->filename}";
        $tempRelPath   = "temp/processing/{$video->id}_merged.tmp";

        try {
            // สร้างโฟลเดอร์ที่จำเป็น
            $disk->makeDirectory("videos/{$video->id}");
            $disk->makeDirectory('temp/processing');

            // สร้างไฟล์ชั่วคราวว่าง ๆ ก่อน
            $writeStream = $disk->writeStream($tempRelPath, '');
            if (! $writeStream) {
                throw new Exception('Failed to create temporary file for merging');
            }
            fclose($writeStream);

            Log::info('Starting chunk merge', [
                'video_id' => $video->id,
                'total_chunks' => $total,
            ]);

            // เปิดไฟล์ปลายทางแบบ append stream
            $destAbs = $disk->path($tempRelPath);
            $destHandle = fopen($destAbs, 'ab');
            if ($destHandle === false) {
                throw new Exception('Failed to open temporary file for writing');
            }

            $processed = 0;
            foreach ($chunks as $chunk) {
                if (! $disk->exists($chunk->chunk_path)) {
                    throw new Exception('Chunk file not found: ' . $chunk->chunk_path);
                }

                $read = $disk->readStream($chunk->chunk_path);
                if ($read === false) {
                    throw new Exception('Failed to read chunk: ' . $chunk->chunk_path);
                }

                // คัดลอก stream (ประหยัดหน่วยความจำกว่าการโหลดทั้งไฟล์ขึ้นมา)
                stream_copy_to_stream($read, $destHandle);
                fclose($read);

                $processed++;
                // อัปเดต progress (40% → 60%)
                $mergeProgress = 40 + (($processed / $total) * 20);
                $video->update(['processing_progress' => (int) round($mergeProgress)]);
            }

            fclose($destHandle);

            // ย้ายไฟล์รวมไปตำแหน่งจริง
            // (ใช้ move ผ่าน Storage เพื่อความเข้ากันได้ของ disk)
            if (! $disk->move($tempRelPath, $mergedRelPath)) {
                throw new Exception('Failed to move merged file to final location');
            }

            // อัปเดตข้อมูลวิดีโอ
            $video->update([
                'video_path' => $mergedRelPath,
                'processing_progress' => 60,
            ]);

            // ล้างชิ้นส่วน
            Log::info('Cleaning up chunks', ['video_id' => $video->id]);

            // ลบไฟล์ชิ้นส่วนใน storage และลบบรรทัด DB
            foreach ($chunks as $chunk) {
                $disk->delete($chunk->chunk_path);
            }
            $chunks->each->delete();

            // ลบโฟลเดอร์ temp ของ session
            if (! empty($uploadSession->session_id)) {
                $disk->deleteDirectory('temp/chunks/' . $uploadSession->session_id);
            }

            Log::info('Chunks merged successfully', [
                'video_id' => $video->id,
                'file_path' => $mergedRelPath,
            ]);

            // ส่งต่อไปประมวลผลวิดีโอ
            ProcessVideoJob::dispatch($video->id)->onQueue('video-processing');

        } catch (Exception $e) {
            Log::error('Failed to merge chunks', [
                'video_id' => $video->id ?? null,
                'error' => $e->getMessage(),
            ]);

            // อัปเดตสถานะล้มเหลว
            $video->update([
                'status' => 'failed',
                'processing_error' => 'Failed to merge chunks: ' . $e->getMessage(),
            ]);

            // ล้างไฟล์ชั่วคราวถ้ามี
            try {
                if ($disk->exists($tempRelPath)) {
                    $disk->delete($tempRelPath);
                }
            } catch (\Throwable $t) {
                // ignore
            }

            throw $e;
        }
    }

    /**
     * Called when the job has failed permanently.
     */
    public function failed(\Throwable $exception): void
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

    /**
     * Helper: set failed status with message and log.
     */
    protected function failWithMessage(Video $video, string $message): void
    {
        Log::error('MergeChunksJob precheck failed', [
            'video_id' => $video->id,
            'error' => $message,
        ]);

        $video->update([
            'status' => 'failed',
            'processing_error' => $message,
        ]);
    }
}
