<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class VideoChunk extends Model
{
    use HasFactory;

    protected $fillable = [
        'upload_session_id',
        'chunk_number',
        'chunk_path',
        'chunk_size',
    ];

    protected $casts = [
        'chunk_number' => 'integer',
        'chunk_size' => 'integer',
    ];

    public function uploadSession()
    {
        return $this->belongsTo(UploadSession::class);
    }
}