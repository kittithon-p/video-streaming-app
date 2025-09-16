<?php

namespace App\Jobs;

use App\Models\UploadSession;
use App\Models\Video;
use App\Models\VideoChunk;
use Exception;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class CleanupFailedUploadsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** จำนวนครั้ง retry */
    public int $tries = 3;

    /** timeout สูงสุดของงาน (วินาที) */
    public int $timeout = 900; // 15 นาที

    /** backoff ระหว่าง retry */
    public array $backoff = [10, 30, 60];

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $disk = Storage::disk('local');

        $lifetimeHours     = (int) env('UPLOAD_SESSION_LIFETIME', 24); // ชั่วโมง
        $orphanKeepHours   = 48; // เก็บ orphaned temp files ไว้ไม่เกินนี้
        $now               = now();

        Log::info('CleanupFailedUploadsJob: starting', [
            'lifetime_hours'   => $lifetimeHours,
            'orphan_keep_hours'=> $orphanKeepHours,
        ]);

        $expiredSessionsCount = 0;
        $orphanedChunksCount  = 0;
        $deletedTempDirsCount = 0;

        /**
         * 1) ล้าง UploadSession ที่หมดอายุ
         * เงื่อนไข: (expires_at < now) หรือ (ไม่มี expires_at แต่ created_at เกิน lifetime)
         * และ status ยังอยู่ใน pending/uploading
         */
        UploadSession::query()
            ->whereIn('status', ['pending', 'uploading'])
            ->where(function ($q) use ($now, $lifetimeHours) {
                $q->whereNotNull('expires_at')->where('expires_at', '<', $now)
                  ->orWhere(function ($q2) use ($now, $lifetimeHours) {
                      $q2->whereNull('expires_at')
                         ->where('created_at', '<', $now->copy()->subHours($lifetimeHours));
                  });
            })
            ->orderBy('id')
            ->chunkById(200, function ($sessions) use ($disk, &$expiredSessionsCount) {
                foreach ($sessions as $session) {
                    $expiredSessionsCount++;

                    Log::info('Cleanup: expiring session', [
                        'upload_session_id' => $session->id,
                        'session_uid'       => $session->session_id,
                    ]);

                    // ลบไฟล์ chunk ทั้งหมด (ทีละชุดเพื่อลดเมม)
                    VideoChunk::where('upload_session_id', $session->id)
                        ->orderBy('id')
                        ->chunkById(500, function ($chunks) use ($disk) {
                            foreach ($chunks as $chunk) {
                                try {
                                    if ($chunk->chunk_path && $disk->exists($chunk->chunk_path)) {
                                        $disk->delete($chunk->chunk_path);
                                    }
                                } catch (Exception $e) {
                                    Log::warning('Cleanup: failed deleting chunk file', [
                                        'chunk_id'  => $chunk->id,
                                        'path'      => $chunk->chunk_path,
                                        'error'     => $e->getMessage(),
                                    ]);
                                }

                                // ลบบันทึก chunk
                                try {
                                    $chunk->delete();
                                } catch (Exception $e) {
                                    Log::warning('Cleanup: failed deleting chunk row', [
                                        'chunk_id' => $chunk->id,
                                        'error'    => $e->getMessage(),
                                    ]);
                                }
                            }
                        });

                    // ลบโฟลเดอร์ temp ของ session (ถ้ามี)
                    if (! empty($session->session_id)) {
                        $tempDir = 'temp/chunks/' . $session->session_id;
                        try {
                            $disk->deleteDirectory($tempDir);
                        } catch (Exception $e) {
                            Log::warning('Cleanup: failed deleting session temp dir', [
                                'dir'   => $tempDir,
                                'error' => $e->getMessage(),
                            ]);
                        }
                    }

                    // อัปเดตสถานะ session
                    try {
                        $session->update(['status' => 'expired']);
                    } catch (Exception $e) {
                        Log::warning('Cleanup: failed updating session status', [
                            'upload_session_id' => $session->id,
                            'error'             => $e->getMessage(),
                        ]);
                    }

                    // ถ้า video ยัง pending ให้ mark failed ด้วยเหตุผลหมดอายุ
                    try {
                        if ($session->video instanceof Video && $session->video->status === 'pending') {
                            $session->video->update([
                                'status'            => 'failed',
                                'processing_error'  => 'Upload session expired',
                            ]);
                        }
                    } catch (Exception $e) {
                        Log::warning('Cleanup: failed updating related video', [
                            'upload_session_id' => $session->id,
                            'video_id'          => optional($session->video)->id,
                            'error'             => $e->getMessage(),
                        ]);
                    }
                }
            });

        /**
         * 2) ล้าง Orphaned chunks (ไม่มี uploadSession)
         */
        VideoChunk::query()
            ->whereDoesntHave('uploadSession')
            ->orderBy('id')
            ->chunkById(500, function ($chunks) use ($disk, &$orphanedChunksCount) {
                foreach ($chunks as $chunk) {
                    $orphanedChunksCount++;
                    Log::warning('Cleanup: deleting orphaned chunk', [
                        'chunk_id' => $chunk->id,
                        'path'     => $chunk->chunk_path,
                    ]);

                    try {
                        if ($chunk->chunk_path && $disk->exists($chunk->chunk_path)) {
                            $disk->delete($chunk->chunk_path);
                        }
                    } catch (Exception $e) {
                        Log::warning('Cleanup: failed deleting orphaned chunk file', [
                            'chunk_id' => $chunk->id,
                            'path'     => $chunk->chunk_path,
                            'error'    => $e->getMessage(),
                        ]);
                    }

                    try {
                        $chunk->delete();
                    } catch (Exception $e) {
                        Log::warning('Cleanup: failed deleting orphaned chunk row', [
                            'chunk_id' => $chunk->id,
                            'error'    => $e->getMessage(),
                        ]);
                    }
                }
            });

        /**
         * 3) ล้างโฟลเดอร์ temp ที่ค้างเกิน 48 ชั่วโมง
         *    - temp/chunks/*
         *    - temp/processing/* (ถ้ามีไฟล์ .tmp ค้าง)
         */
        try {
            // temp/chunks
            foreach ($disk->directories('temp/chunks') as $dir) {
                $last = $disk->lastModified($dir);
                if ($last < $now->copy()->subHours($orphanKeepHours)->timestamp) {
                    $disk->deleteDirectory($dir);
                    $deletedTempDirsCount++;
                    Log::info('Cleanup: deleted old temp/chunks dir', ['dir' => $dir]);
                }
            }
        } catch (Exception $e) {
            Log::warning('Cleanup: failed scanning temp/chunks directories', [
                'error' => $e->getMessage(),
            ]);
        }

        try {
            // temp/processing
            foreach ($disk->files('temp/processing') as $file) {
                $last = $disk->lastModified($file);
                if ($last < $now->copy()->subHours($orphanKeepHours)->timestamp) {
                    $disk->delete($file);
                    Log::info('Cleanup: deleted old temp/processing file', ['file' => $file]);
                }
            }
        } catch (Exception $e) {
            Log::warning('Cleanup: failed scanning temp/processing files', [
                'error' => $e->getMessage(),
            ]);
        }

        Log::info('CleanupFailedUploadsJob: completed', [
            'expired_sessions' => $expiredSessionsCount,
            'orphaned_chunks'  => $orphanedChunksCount,
            'deleted_temp_dirs'=> $deletedTempDirsCount,
        ]);
    }
}
