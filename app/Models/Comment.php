<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A comment on a project, or on one of its BOQs when boq_id is set. */
class Comment extends Model
{
    protected $fillable = ['organisation_id', 'project_id', 'boq_id', 'user_id', 'body', 'mentions'];

    protected function casts(): array
    {
        return ['mentions' => 'array'];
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
}
