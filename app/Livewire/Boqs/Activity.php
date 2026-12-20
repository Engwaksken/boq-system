<?php

namespace App\Livewire\Boqs;

use App\Models\AuditLog;
use App\Models\Boq;
use App\Models\BoqItemPriceHistory;
use App\Support\Activity as ActivityLog;
use Illuminate\Support\Collection;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Who changed what and when on one BOQ: review decisions, clarifications,
 * imports and revisions (audit log) merged with every rate change (price history).
 */
class Activity extends Component
{
    #[Locked]
    public int $boqId;

    public int $limit = 50;

    public function mount(Boq $boq): void
    {
        abort_unless(auth()->user()->can('view', $boq), 403);
        $this->boqId = $boq->id;
    }

    public function placeholder(): string
    {
        return '<div class="boq-card p-6 text-sm text-slate-500">'.e(__('Loading activity…')).'</div>';
    }

    public function showMore(): void
    {
        $this->limit = min($this->limit + 50, 500);
    }

    /** @return Collection<int, array{at: \Carbon\CarbonInterface, user: ?string, action: string, detail: string}> */
    private function entries(Boq $boq): Collection
    {
        $logs = AuditLog::query()->with('user:id,name')
            ->where('reference', ActivityLog::boqRef($boq->id))
            ->latest()->limit($this->limit + 1)->get()
            ->map(fn (AuditLog $log) => [
                'at' => $log->created_at,
                'user' => $log->user?->name,
                'action' => self::label($log->action),
                'detail' => self::detail($log),
            ]);

        $rates = BoqItemPriceHistory::query()->with(['user:id,name', 'boqItem:id,item_code,description'])
            ->where('boq_id', $boq->id)
            ->latest('changed_at')->limit($this->limit + 1)->get()
            ->map(fn (BoqItemPriceHistory $change) => [
                'at' => $change->changed_at,
                'user' => $change->user?->name,
                'action' => __('Rate changed'),
                'detail' => trim(($change->boqItem?->item_code ? $change->boqItem->item_code.' · ' : '').\Illuminate\Support\Str::limit((string) $change->boqItem?->description, 60)
                    .' — '.str_replace('_', ' ', $change->field).': '
                    .($change->old_value !== null ? \App\Support\Format::number((float) $change->old_value, 2) : __('none'))
                    .' → '.($change->new_value !== null ? \App\Support\Format::number((float) $change->new_value, 2) : __('none'))),
            ]);

        return $logs->concat($rates)->sortByDesc('at')->values();
    }

    public static function label(string $action): string
    {
        return match ($action) {
            'boq_item.reviewed' => __('Item reviewed'),
            'boq_item.approved' => __('Item approved'),
            'boq_item.rejected' => __('Item rejected'),
            'boq_item.clarification_requested' => __('Clarification requested'),
            'boq.estimates_imported' => __('Estimates imported'),
            'boq.revision_created' => __('Revision created'),
            'boq.revised' => __('Superseded by a revision'),
            'follow_up.created' => __('Follow-up added'),
            'follow_up.completed' => __('Follow-up completed'),
            'follow_up.reopened' => __('Follow-up reopened'),
            'follow_up.reassigned' => __('Follow-up reassigned'),
            'follow_up.rescheduled' => __('Follow-up rescheduled'),
            'comment.posted' => __('Comment posted'),
            default => \Illuminate\Support\Str::of($action)->replace(['.', '_'], ' ')->ucfirst()->toString(),
        };
    }

    public static function detail(AuditLog $log): string
    {
        $new = $log->new_value ?? [];
        $parts = [];
        foreach (['title', 'question', 'reason', 'rate', 'version', 'updated', 'body', 'due_date'] as $key) {
            if (isset($new[$key]) && $new[$key] !== '') {
                $value = is_numeric($new[$key]) && $key === 'rate' ? \App\Support\Format::number((float) $new[$key], 2) : (string) $new[$key];
                $parts[] = \Illuminate\Support\Str::limit($value, 120);
            }
        }

        return implode(' · ', $parts);
    }

    public function render()
    {
        $boq = Boq::findOrFail($this->boqId);
        abort_unless(auth()->user()->can('view', $boq), 403);
        $entries = $this->entries($boq);

        return view('livewire.boqs.activity', [
            'entries' => $entries->take($this->limit),
            'hasMore' => $entries->count() > $this->limit,
        ]);
    }
}
