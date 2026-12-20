<?php

namespace App\Services;

use App\Models\Boq;
use App\Models\BoqItem;
use App\Models\Project;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The dashboard's "Today" action queue: what needs the user's attention across the
 * projects and BOQs they can access, built only from real, authorised data.
 *
 * Each entry is one kind of issue with a count, a reason, a severity and a link to
 * the exact filtered list where it can be resolved. Entries are ordered blocking
 * first, then warnings, then information; within a severity, by count.
 * An issue resolved at its source (an item approved, a date updated, a BOQ added)
 * drops out of the queue on the next refresh.
 */
class TodayQueue
{
    public const BLOCKING = 'blocking';

    public const WARNING = 'warning';

    public const INFO = 'info';

    private const SEVERITY_ORDER = [self::BLOCKING => 0, self::WARNING => 1, self::INFO => 2];

    /** Records named on each entry; the link opens the full list. */
    private const EXAMPLES = 3;

    /** Every entry key, for validating dismiss/defer requests. */
    public const KEYS = ['overdue', 'due-soon', 'draft-no-boq', 'no-date', 'pending', 'unmatched', 'unpriced', 'price-changes', 'follow-ups'];

    /**
     * Entries the user has not dismissed or deferred.
     */
    public function for(User $user): Collection
    {
        return $this->entries($user)->whereNull('snooze')->values();
    }

    /**
     * Every entry with work in it, each with 'snooze' set to the user's dismissal or
     * deferral that currently hides it (or null). A dismissal stops hiding once the
     * count grows past the dismissed count; a deferral once its date passes. Stale
     * snoozes are removed so the next dismissal starts fresh.
     *
     * @return Collection<int, array{key: string, severity: string, icon: string, count: int, title: string, reason: string, url: string, records: list<array{label: string, sublabel: ?string, url: string, owner: ?string, due: ?\Carbon\CarbonInterface, count: ?int}>}>
     */
    public function entries(User $user): Collection
    {
        $entries = collect();
        $windowDays = (int) config('boqs.deadline_warning_days', 7);
        $canProjects = $user->hasPermission('projects.view');
        $canBoqs = $user->hasPermission('boq.view');

        if ($canProjects) {
            $entries->push($this->overdueProjects($user));
            $entries->push($this->dueSoonProjects($user, $windowDays));
            $entries->push($this->draftsWithoutBoqs($user));
            $entries->push($this->projectsWithoutDates($user));
            $entries->push($this->followUps($user));
        }

        if ($canBoqs) {
            $entries->push($this->boqItems($user, 'pending', self::WARNING, 'fa-clipboard-check',
                __('Items awaiting review'), __('Suggested rates must be reviewed before they are approved.')));
            $entries->push($this->boqItems($user, 'unmatched', self::WARNING, 'fa-link-slash',
                __('Unmatched items'), __('These items are not linked to a material or supplier price.')));
            $entries->push($this->boqItems($user, 'unpriced', self::WARNING, 'fa-tag',
                __('Items without a suggested price'), __('No rate has been found for these items yet.')));
        }

        if ($user->hasPermission('hardware-prices.view')) {
            $entries->push($this->priceChanges($user));
        }

        $snoozes = $user->todayQueueSnoozes()->get()->keyBy('entry_key');

        return $entries
            ->filter(fn (?array $entry) => $entry !== null && $entry['count'] > 0)
            ->map(function (array $entry) use ($snoozes) {
                $snooze = $snoozes->get($entry['key']);
                if ($snooze && ! $snooze->hides($entry['count'])) {
                    $snooze->delete();
                    $snooze = null;
                }

                return $entry + ['snooze' => $snooze];
            })
            ->sortBy([
                fn ($a, $b) => self::SEVERITY_ORDER[$a['severity']] <=> self::SEVERITY_ORDER[$b['severity']],
                fn ($a, $b) => $b['count'] <=> $a['count'],
            ])
            ->values();
    }

    /**
     * One plain sentence for the top of the dashboard, e.g. "3 items need review;
     * 2 supplier prices changed; 1 project deadline is approaching."
     */
    public function summary(Collection $entries): ?string
    {
        $count = fn (string $key) => (int) ($entries->firstWhere('key', $key)['count'] ?? 0);
        $parts = array_filter([
            $count('overdue') ? trans_choice(':count project is overdue|:count projects are overdue', $count('overdue'), ['count' => $count('overdue')]) : null,
            $count('pending') ? trans_choice(':count item needs review|:count items need review', $count('pending'), ['count' => $count('pending')]) : null,
            $count('price-changes') ? trans_choice(':count supplier price changed|:count supplier prices changed', $count('price-changes'), ['count' => $count('price-changes')]) : null,
            $count('due-soon') ? trans_choice(':count project deadline is approaching|:count project deadlines are approaching', $count('due-soon'), ['count' => $count('due-soon')]) : null,
        ]);

        return $parts === [] ? null : implode('; ', $parts).'.';
    }

    /** Projects whose dates are tracked: open (draft or active), not completed or archived. */
    private function openProjects(User $user): Builder
    {
        return Project::accessibleTo($user)->whereIn('status', ['draft', 'active']);
    }

    private function overdueProjects(User $user): array
    {
        $query = $this->openProjects($user)
            ->whereNotNull('expected_completion_date')
            ->whereDate('expected_completion_date', '<', now()->toDateString());

        return $this->projectEntry('overdue', self::BLOCKING, 'fa-triangle-exclamation',
            __('Overdue projects'), __('The expected completion date has passed. Update progress or the date.'),
            $query->orderBy('expected_completion_date'), route('projects.index', ['filter' => 'overdue']));
    }

    private function dueSoonProjects(User $user, int $days): array
    {
        $query = $this->openProjects($user)
            ->whereNotNull('expected_completion_date')
            ->whereDate('expected_completion_date', '>=', now()->toDateString())
            ->whereDate('expected_completion_date', '<=', now()->addDays($days)->toDateString());

        return $this->projectEntry('due-soon', self::WARNING, 'fa-clock',
            __('Deadlines approaching'), trans_choice('Expected completion within :count day.|Expected completion within :count days.', $days, ['count' => $days]),
            $query->orderBy('expected_completion_date'), route('projects.index', ['filter' => 'due-soon']));
    }

    private function draftsWithoutBoqs(User $user): array
    {
        $query = Project::accessibleTo($user)->where('status', 'draft')->whereDoesntHave('boqs');

        return $this->projectEntry('draft-no-boq', self::INFO, 'fa-file-circle-plus',
            __('Draft projects without a BOQ'), __('Add a BOQ to begin pricing and review.'),
            $query->latest(), route('projects.index', ['filter' => 'draft-no-boq']));
    }

    private function projectsWithoutDates(User $user): array
    {
        $query = $this->openProjects($user)->whereNull('expected_completion_date');

        return $this->projectEntry('no-date', self::INFO, 'fa-calendar-xmark',
            __('Projects without a completion date'), __('Deadlines cannot be tracked until a date is set.'),
            $query->latest(), route('projects.index', ['filter' => 'no-date']));
    }

    /** Open follow-ups assigned to the user on projects they can still access. */
    private function followUps(User $user): array
    {
        $query = \App\Models\FollowUp::query()->open()
            ->where('assigned_to', $user->id)
            ->whereIn('project_id', Project::accessibleTo($user)->select('projects.id'));

        $count = (clone $query)->count();
        $overdue = $count === 0 ? 0 : (clone $query)->whereDate('due_date', '<', now()->toDateString())->count();

        $items = $count === 0 ? collect() : $query->with(['project:id,name', 'creator:id,name'])
            ->orderByRaw('due_date IS NULL')->orderBy('due_date')->orderBy('id')
            ->limit(self::EXAMPLES)->get();

        $records = $items->map(fn (\App\Models\FollowUp $followUp) => [
            'label' => $followUp->title,
            'sublabel' => $followUp->project?->name,
            'url' => route('projects.show', $followUp->project_id).'#follow-ups',
            'owner' => $followUp->creator?->name,
            'due' => $followUp->due_date,
            'count' => null,
        ])->all();

        return [
            'key' => 'follow-ups',
            'severity' => $overdue > 0 ? self::BLOCKING : self::WARNING,
            'icon' => 'fa-list-check',
            'count' => $count,
            'title' => __('Your follow-ups'),
            'reason' => $overdue > 0
                ? trans_choice(':count follow-up is past its due date.|:count follow-ups are past their due date.', $overdue, ['count' => $overdue])
                : __('Open tasks assigned to you.'),
            'url' => $records[0]['url'] ?? route('projects.index'),
            'records' => $records,
        ];
    }

    private function projectEntry(string $key, string $severity, string $icon, string $title, string $reason, Builder $query, string $url): array
    {
        $count = (clone $query)->count();
        $canEdit = auth()->user()?->hasPermission('projects.edit') ?? false;
        $records = $count === 0 ? [] : $query->with('user:id,name')->limit(self::EXAMPLES)
            ->get(['id', 'name', 'code', 'status', 'user_id', 'expected_completion_date'])
            ->map(fn (Project $project) => [
                'label' => $project->name,
                'sublabel' => $project->code,
                'url' => route('projects.show', $project),
                'owner' => $project->user?->name,
                'due' => $project->expected_completion_date,
                'count' => null,
                // Quick action: fix the date or progress without leaving the flow.
                'action' => $canEdit && in_array($key, ['overdue', 'due-soon', 'no-date'], true)
                    ? ['label' => __('Update dates'), 'url' => route('projects.edit', $project)]
                    : null,
            ])->all();

        return compact('key', 'severity', 'icon', 'count', 'title', 'reason', 'url', 'records');
    }

    /**
     * Items in a given state across visible BOQs. "unmatched" (not linked to a price)
     * and "unpriced" (no suggested rate yet) are counted separately, as on the BOQ page.
     */
    private function boqItems(User $user, string $state, string $severity, string $icon, string $title, string $reason): array
    {
        $items = BoqItem::query()->whereIn('boq_id', Boq::visibleTo($user)->select('boqs.id'));
        $items = match ($state) {
            'pending' => $items->where('status', 'pending'),
            'unmatched' => $items->needsMatch(),
            'unpriced' => $items->needsPrice(),
        };

        $count = (clone $items)->count();
        $records = [];

        if ($count > 0) {
            $perBoq = (clone $items)->selectRaw('boq_id, COUNT(*) as aggregate')
                ->groupBy('boq_id')->orderByDesc('aggregate')->limit(self::EXAMPLES)
                ->pluck('aggregate', 'boq_id');
            $boqs = Boq::with('owner:id,name')->whereIn('id', $perBoq->keys())->get(['id', 'name', 'code', 'owner_id'])->keyBy('id');

            foreach ($perBoq as $boqId => $boqCount) {
                if ($boq = $boqs->get($boqId)) {
                    $records[] = [
                        'label' => $boq->name,
                        'sublabel' => $boq->code,
                        'url' => route('boqs.show', ['boq' => $boq, 'status' => $state]),
                        'owner' => $boq->owner?->name,
                        'due' => null,
                        'count' => (int) $boqCount,
                    ];
                }
            }
        }

        $url = $records[0]['url'] ?? route('boqs.index');

        return ['key' => $state] + compact('severity', 'icon', 'count', 'title', 'reason', 'url', 'records');
    }

    private function priceChanges(User $user): array
    {
        $days = (string) config('boqs.price_change_days', 7);
        $changes = app(HardwarePriceChanges::class);
        $filters = HardwarePriceChanges::filters(['period' => $days]);
        $count = $changes->base($user->organisation_id, $filters)->count();

        return [
            'key' => 'price-changes',
            'severity' => self::INFO,
            'icon' => 'fa-arrow-trend-up',
            'count' => $count,
            'title' => __('Supplier price changes'),
            'reason' => trans_choice('Prices changed in the last :count day. Check affected BOQ rates.|Prices changed in the last :count days. Check affected BOQ rates.', (int) $days, ['count' => (int) $days]),
            'url' => route('hardware-prices.changes', ['period' => $days]),
            'records' => [],
        ];
    }
}
