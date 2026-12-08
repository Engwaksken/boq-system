<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A user's dismissal or deferral of one kind of Today queue entry. */
class TodayQueueSnooze extends Model
{
    public const DISMISS = 'dismiss';

    public const DEFER = 'defer';

    protected $fillable = ['user_id', 'entry_key', 'action', 'reason', 'count_at_snooze', 'until'];

    protected function casts(): array
    {
        return ['until' => 'datetime', 'count_at_snooze' => 'integer'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Whether this still hides an entry that now has $count items: a deferral
     * until its date passes; a dismissal until the count grows (new work arrived).
     */
    public function hides(int $count): bool
    {
        return $this->action === self::DEFER
            ? $this->until !== null && $this->until->isFuture()
            : $count <= $this->count_at_snooze;
    }
}
