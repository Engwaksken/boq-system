<?php

namespace App\Support;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * Records who did what in the activity history (audit_logs). The reference
 * groups entries for one BOQ ("boq:12") or project ("project:3") so their
 * history pages can list them. Recording never breaks the action itself.
 */
final class Activity
{
    public static function record(string $action, ?Model $entity, ?string $reference, ?array $previous = null, ?array $new = null, ?int $organisationId = null): void
    {
        try {
            $user = auth()->user();
            $request = app()->bound('request') ? request() : null;

            AuditLog::create([
                'user_id' => $user?->id,
                'organisation_id' => $organisationId ?? $user?->organisation_id,
                'action' => $action,
                'entity_type' => $entity ? $entity::class : null,
                'entity_id' => $entity?->getKey(),
                'previous_value' => $previous,
                'new_value' => $new,
                'ip_address' => $request?->ip(),
                'user_agent' => $request ? mb_substr((string) $request->userAgent(), 0, 255) : null,
                'locale' => app()->getLocale(),
                'reference' => $reference,
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    public static function boqRef(int $boqId): string
    {
        return 'boq:'.$boqId;
    }

    public static function projectRef(int $projectId): string
    {
        return 'project:'.$projectId;
    }
}
