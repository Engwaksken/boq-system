<?php

namespace App\Services;

use App\Models\Boq;
use App\Models\BoqItem;
use App\Models\Project;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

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
    public const KEYS = ['overdue', 'due-soon', 'draft-no-boq', 'no-date', 'pending', 'unmatched', 'unpriced', 'price-changes', 'follow-ups', 'price-impact', 'awaiting-approval', 'over-budget'];

    /**
     * What each role looks at first. Within a severity, entries in the user's focus
     * come before the rest, so a quantity surveyor sees review work first and a
     * finance officer sees budgets first, from the same underlying data.
     *
     * @var array<string, list<string>>
     */
    public const ROLE_FOCUS = [
        'project-manager' => ['overdue', 'follow-ups', 'awaiting-approval', 'due-soon', 'over-budget'],
        'quantity-surveyor' => ['pending', 'price-impact', 'unpriced', 'unmatched'],
        'procurement-officer' => ['price-impact', 'price-changes', 'unmatched', 'unpriced'],
        'finance' => ['over-budget', 'awaiting-approval'],
        'site-engineer' => ['follow-ups', 'overdue', 'due-soon'],
        'civil-engineer' => ['follow-ups', 'pending', 'overdue'],
        'contractor' => ['follow-ups', 'due-soon'],
        'consultant' => ['awaiting-approval', 'pending', 'follow-ups'],
        'administrator' => ['awaiting-approval', 'over-budget', 'overdue', 'price-impact'],
        'user' => ['awaiting-approval', 'over-budget', 'overdue', 'price-impact'],
    ];

    /** Most open projects checked for budget overruns per refresh (keeps the dashboard fast). */
    private const BUDGET_PROJECT_LIMIT = 20;

    private const BUDGET_CACHE_MINUTES = 10;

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
            $entries->push($this->priceImpact($user));

            if ($user->hasPermission('boq.approve')) {
                $entries->push($this->boqItems($user, 'reviewed', self::WARNING, 'fa-stamp',
                    __('Waiting for your approval'), __('Reviewed rates are ready to approve.'), 'awaiting-approval'));
            }
        }

        if ($canProjects && $user->hasPermission('reports.view')) {
            $entries->push($this->overBudget($user));
        }

        if ($user->hasPermission('hardware-prices.view')) {
            $entries->push($this->priceChanges($user));
        }

        $snoozes = $user->todayQueueSnoozes()->get()->keyBy('entry_key');
        $focus = array_flip($this->focusFor($user));

        return $entries
            ->filter(fn (?array $entry) => $entry !== null && $entry['count'] > 0)
            ->map(function (array $entry) use ($snoozes, $focus) {
                $snooze = $snoozes->get($entry['key']);
                if ($snooze && ! $snooze->hides($entry['count'])) {
                    $snooze->delete();
                    $snooze = null;
                }

                return $entry + ['snooze' => $snooze, 'focus' => isset($focus[$entry['key']])];
            })
            ->sortBy([
                fn ($a, $b) => self::SEVERITY_ORDER[$a['severity']] <=> self::SEVERITY_ORDER[$b['severity']],
                fn ($a, $b) => ($focus[$a['key']] ?? PHP_INT_MAX) <=> ($focus[$b['key']] ?? PHP_INT_MAX),
                fn ($a, $b) => $b['count'] <=> $a['count'],
            ])
            ->values();
    }

    /**
     * The entry keys this user's roles look at first, in order (roles merged in the
     * order they are listed in ROLE_FOCUS, duplicates dropped).
     *
     * @return list<string>
     */
    public function focusFor(User $user): array
    {
        $roles = $user->roles()->pluck('slug')->all();
        if ($user->organisation_id === null || $roles === []) {
            $roles[] = 'user';
        }

        $keys = [];
        foreach (self::ROLE_FOCUS as $role => $roleKeys) {
            if (in_array($role, $roles, true)) {
                array_push($keys, ...$roleKeys);
            }
        }

        return array_values(array_unique($keys));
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
            $count('over-budget') ? trans_choice(':count project is over budget|:count projects are over budget', $count('over-budget'), ['count' => $count('over-budget')]) : null,
            $count('awaiting-approval') ? trans_choice(':count item is waiting for your approval|:count items are waiting for your approval', $count('awaiting-approval'), ['count' => $count('awaiting-approval')]) : null,
            $count('pending') ? trans_choice(':count item needs review|:count items need review', $count('pending'), ['count' => $count('pending')]) : null,
            $count('price-impact') ? trans_choice(':count BOQ item uses an old supplier price|:count BOQ items use an old supplier price', $count('price-impact'), ['count' => $count('price-impact')]) : null,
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
    private function boqItems(User $user, string $state, string $severity, string $icon, string $title, string $reason, ?string $key = null): array
    {
        $items = BoqItem::query()->whereIn('boq_id', Boq::visibleTo($user)->select('boqs.id'));
        $items = match ($state) {
            'pending' => $items->where('status', 'pending'),
            'reviewed' => $items->where('status', 'reviewed'),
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

        return ['key' => $key ?? $state] + compact('severity', 'icon', 'count', 'title', 'reason', 'url', 'records');
    }

    /** BOQ items still on an old supplier price, grouped by BOQ, with the total change. */
    private function priceImpact(User $user): array
    {
        $impact = app(PriceImpact::class);
        $stale = $impact->staleItems($user);
        $summary = $impact->summary($stale);
        $records = [];

        if ($summary['count'] > 0) {
            $perBoq = (clone $stale)->reorder()->toBase()
                ->select('boq_items.boq_id', DB::raw('COUNT(*) as aggregate'))
                ->groupBy('boq_items.boq_id')->orderByDesc('aggregate')->limit(self::EXAMPLES)
                ->pluck('aggregate', 'boq_id');
            $boqs = Boq::with('owner:id,name')->whereIn('id', $perBoq->keys())->get(['id', 'name', 'code', 'owner_id'])->keyBy('id');

            foreach ($perBoq as $boqId => $boqCount) {
                if ($boq = $boqs->get($boqId)) {
                    $records[] = [
                        'label' => $boq->name,
                        'sublabel' => $boq->code,
                        'url' => route('boqs.show', ['boq' => $boq, 'status' => 'price-changed']),
                        'owner' => $boq->owner?->name,
                        'due' => null,
                        'count' => (int) $boqCount,
                    ];
                }
            }
        }

        return [
            'key' => 'price-impact',
            'severity' => self::WARNING,
            'icon' => 'fa-arrows-rotate',
            'count' => $summary['count'],
            'title' => __('Supplier prices changed on your BOQs'),
            'reason' => __('These items still use an old price (:up up, :down down). Open a BOQ and choose "Update to current prices".',
                ['up' => $summary['up'], 'down' => $summary['down']]),
            'url' => $records[0]['url'] ?? route('boqs.index'),
            'records' => $records,
        ];
    }

    /**
     * Open projects where linked spending has passed the approved BOQ budget.
     * Checks the most recently updated projects only, and keeps the result for a
     * few minutes per user: budgets move slowly and the check costs several queries
     * per project.
     */
    private function overBudget(User $user): array
    {
        $over = \Illuminate\Support\Facades\Cache::remember('today-over-budget:'.$user->id, now()->addMinutes(self::BUDGET_CACHE_MINUTES), function () use ($user) {
            $accounting = app(ProjectAccountingService::class);

            return $this->openProjects($user)->with('user:id,name')->latest('updated_at')
                ->limit(self::BUDGET_PROJECT_LIMIT)->get()
                ->map(fn (Project $project) => ['project' => $project, 'totals' => $accounting->breakdown($project)])
                ->filter(fn (array $row) => $row['totals']['budget'] > 0 && $row['totals']['spent'] > $row['totals']['budget'])
                ->map(fn (array $row) => [
                    'id' => $row['project']->id,
                    'name' => (string) $row['project']->name,
                    'owner' => $row['project']->user?->name,
                    'currency' => $row['totals']['currency'],
                    'spent' => (float) $row['totals']['spent'],
                    'budget' => (float) $row['totals']['budget'],
                ])
                ->values()->all();
        });

        return [
            'key' => 'over-budget',
            'severity' => self::BLOCKING,
            'icon' => 'fa-sack-xmark',
            'count' => count($over),
            'title' => __('Projects over budget'),
            'reason' => __('Recorded spending is more than the approved BOQ total.'),
            'url' => route('reports.accounting'),
            'records' => array_map(fn (array $row) => [
                'label' => $row['name'],
                'sublabel' => __(':spent of :budget', [
                    'spent' => \App\Support\Format::money($row['spent'], $row['currency']),
                    'budget' => \App\Support\Format::money($row['budget'], $row['currency']),
                ]),
                'url' => route('projects.show', $row['id']),
                'owner' => $row['owner'],
                'due' => null,
                'count' => null,
            ], array_slice($over, 0, self::EXAMPLES)),
        ];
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
