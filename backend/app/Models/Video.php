<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Video extends Model
{
    use HasFactory;

    protected $fillable = [
        'title',
        'description',
        'thumbnail',
        'original_filename',
        'video_path',
        'hls_path',
        'duration',
        'resolution',
        'file_size',
        'status',
        'processing_error',
        'processing_progress',
        'processing_started_at',
        'processing_completed_at',
    ];

    protected $casts = [
        'processing_started_at' => 'datetime',
        'processing_completed_at' => 'datetime',
        'file_size' => 'integer',
        'duration' => 'integer',
        'processing_progress' => 'integer',
    ];

    protected $appends = ['status_label', 'formatted_file_size', 'formatted_duration'];

    public function uploadSessions()
    {
        return $this->hasMany(UploadSession::class);
    }

    public function getStatusLabelAttribute()
    {
        return match($this->status) {
            'pending' => 'รอดำเนินการ',
            'processing' => 'กำลังประมวลผล',
            'completed' => 'เสร็จสิ้น',
            'failed' => 'ล้มเหลว',
            default => 'ไม่ทราบสถานะ'
        };
    }

    public function getFormattedFileSizeAttribute()
    {
        if (!$this->file_size) return null;
        
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $bytes = $this->file_size;
        $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
        $pow = min($pow, count($units) - 1);
        
        return round($bytes / (1 << (10 * $pow)), 2) . ' ' . $units[$pow];
    }

    public function getFormattedDurationAttribute()
    {
        if (!$this->duration) return null;
        
        $hours = floor($this->duration / 3600);
        $minutes = floor(($this->duration % 3600) / 60);
        $seconds = $this->duration % 60;
        
        if ($hours > 0) {
            return sprintf('%02d:%02d:%02d', $hours, $minutes, $seconds);
        }
        
        return sprintf('%02d:%02d', $minutes, $seconds);
    }

    public function isProcessing()
    {
        return $this->status === 'processing';
    }

    public function isCompleted()
    {
        return $this->status === 'completed';
    }

    public function isFailed()
    {
        return $this->status === 'failed';
    }
}