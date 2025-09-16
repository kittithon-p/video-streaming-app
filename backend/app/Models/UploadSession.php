<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class UploadSession extends Model
{
    use HasFactory;

    protected $fillable = [
        'session_id',
        'video_id',
        'filename',
        'file_size',
        'chunk_size',
        'total_chunks',
        'uploaded_chunks',
        'status',
        'expires_at',
    ];

    protected $casts = [
        'expires_at' => 'datetime',
        'file_size' => 'integer',
        'chunk_size' => 'integer',
        'total_chunks' => 'integer',
        'uploaded_chunks' => 'integer',
    ];

    protected static function boot()
    {
        parent::boot();
        
        static::creating(function ($model) {
            if (empty($model->session_id)) {
                $model->session_id = Str::uuid()->toString();
            }
        });
    }

    public function video()
    {
        return $this->belongsTo(Video::class);
    }

    public function chunks()
    {
        return $this->hasMany(VideoChunk::class);
    }

    public function getUploadProgressAttribute()
    {
        if ($this->total_chunks === 0) return 0;
        return round(($this->uploaded_chunks / $this->total_chunks) * 100, 2);
    }

    public function isExpired()
    {
        return $this->expires_at->isPast();
    }

    public function isCompleted()
    {
        return $this->status === 'completed';
    }

    public function markAsCompleted()
    {
        $this->update([
            'status' => 'completed',
            'uploaded_chunks' => $this->total_chunks,
        ]);
    }

    public function markAsFailed()
    {
        $this->update(['status' => 'failed']);
    }
}