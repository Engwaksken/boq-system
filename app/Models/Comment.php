<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A comment on a project, or on one of its BOQs when boq_id is set. */
class Comment extends Model
{
    protected $fillable = ['organisation_id', 'project_id', 'boq_id', 'user_id', 'body', 'mentions', 'client_reference'];

    protected function casts(): array
    {
        return ['mentions' => 'array'];
    }

    protected static function booted(): void
    {
        // Photo rows go with the comment (cascade); their files are removed here.
        static::deleting(fn (self $comment) => app(\App\Services\CommentPhotoService::class)->deleteFiles($comment));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function boq(): BelongsTo
    {
        return $this->belongsTo(Boq::class);
    }

    public function photos(): HasMany
    {
        return $this->hasMany(CommentPhoto::class);
    }
}
