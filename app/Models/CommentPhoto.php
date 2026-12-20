<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A photo attached to a project comment (a site note sent from the phone). */
class CommentPhoto extends Model
{
    protected $fillable = [
        'comment_id', 'uploaded_by', 'original_filename', 'mime_type',
        'file_size', 'storage_path', 'storage_disk', 'sha256',
    ];

    protected function casts(): array
    {
        return ['file_size' => 'integer'];
    }

    public function comment(): BelongsTo
    {
        return $this->belongsTo(Comment::class);
    }
}
