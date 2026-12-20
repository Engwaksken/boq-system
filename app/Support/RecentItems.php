<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * The projects and BOQs a user opened most recently, for the search dialog
 * (Ctrl+K) and for preselecting a project in quick-add forms. Kept in the cache:
 * losing it only empties the list, and every entry is re-checked for access
 * before it is shown.
 */
final class RecentItems
{
    private const LIMIT = 8;

    private const DAYS = 30;

    public static function record(User $user, string $type, int $id, string $label, ?string $sublabel = null): void
    {
        try {
            $items = array_values(array_filter(self::raw($user), fn (array $item) => ! ($item['type'] === $type && $item['id'] === $id)));
            array_unshift($items, ['type' => $type, 'id' => $id, 'label' => mb_substr($label, 0, 120), 'sublabel' => $sublabel ? mb_substr($sublabel, 0, 80) : null]);
            Cache::put(self::key($user), array_slice($items, 0, self::LIMIT), now()->addDays(self::DAYS));
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** @return list<array{type: string, id: int, label: string, sublabel: ?string}> */
    public static function raw(User $user): array
    {
        try {
            $items = Cache::get(self::key($user), []);

            return is_array($items) ? array_values($items) : [];
        } catch (Throwable) {
            return [];
        }
    }

    /** Id of the project the user worked on last (opened directly, or through one of its BOQs). */
    public static function lastProjectId(User $user): ?int
    {
        foreach (self::raw($user) as $item) {
            if ($item['type'] === 'project') {
                return $item['id'];
            }
            if ($item['type'] === 'boq' && ($projectId = \App\Models\Boq::whereKey($item['id'])->value('project_id'))) {
                return (int) $projectId;
            }
        }

        return null;
    }

    private static function key(User $user): string
    {
        return 'recent-items:'.$user->id;
    }
}
