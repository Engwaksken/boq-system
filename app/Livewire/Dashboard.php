<?php

namespace App\Livewire;

use App\Models\Boq;
use App\Models\HardwarePrice;
use App\Models\Project;
use App\Services\SubscriptionService;
use App\Services\TodayQueue;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.app')]
class Dashboard extends Component
{
    use \App\Livewire\Concerns\ExportsTables;

    protected function exportViewData(): array
    {
        return ['summary' => [
            ['metric' => __('Projects'), 'value' => $this->projectsCount],
            ['metric' => __('BOQs'), 'value' => $this->boqsCount],
            ['metric' => __('Hardware prices'), 'value' => $this->hardwarePricesCount],
        ], 'projects' => Project::accessibleTo(auth()->user())->latest()->get()];
    }
    public int $projectsCount = 0;

    public int $boqsCount = 0;

    public int $hardwarePricesCount = 0;

    public $subscription = null;

    public $recentProjects;

    /** When the Today queue was last built, shown so users know how current it is. */
    public ?string $refreshedAt = null;

    /** Entry being dismissed; the dismiss dialog asks for a reason. */
    public ?string $dismissingKey = null;

    public string $dismissReason = '';

    public bool $showSnoozed = false;

    /** Hide an entry until tomorrow or next week. */
    public function deferEntry(string $key, int $days): void
    {
        abort_unless(in_array($key, TodayQueue::KEYS, true) && in_array($days, [1, 7], true), 422);

        $this->snooze($key, \App\Models\TodayQueueSnooze::DEFER, null, now()->addDays($days)->startOfDay());
        session()->flash('message', $days === 1 ? __('Hidden until tomorrow.') : __('Hidden for a week.'));
    }

    public function startDismiss(string $key): void
    {
        abort_unless(in_array($key, TodayQueue::KEYS, true), 422);
        $this->dismissingKey = $key;
        $this->dismissReason = '';
        $this->resetValidation();
    }

    /** Hide an entry, with a reason, until new work of that kind arrives. */
    public function confirmDismiss(): void
    {
        abort_unless(in_array($this->dismissingKey, TodayQueue::KEYS, true), 422);
        $this->validate(['dismissReason' => ['required', 'string', 'min:3', 'max:500']], [], ['dismissReason' => __('reason')]);

        $this->snooze($this->dismissingKey, \App\Models\TodayQueueSnooze::DISMISS, trim($this->dismissReason), null);
        $this->dismissingKey = null;
        $this->dismissReason = '';
        session()->flash('message', __('Dismissed. It will come back if new items appear.'));
    }

    public function cancelDismiss(): void
    {
        $this->dismissingKey = null;
        $this->dismissReason = '';
    }

    /** Show a dismissed or deferred entry again. */
    public function restoreEntry(string $key): void
    {
        auth()->user()->todayQueueSnoozes()->where('entry_key', $key)->delete();
    }

    private function snooze(string $key, string $action, ?string $reason, $until): void
    {
        $user = auth()->user();
        $entry = app(TodayQueue::class)->entries($user)->firstWhere('key', $key);

        $user->todayQueueSnoozes()->updateOrCreate(['entry_key' => $key], [
            'action' => $action,
            'reason' => $reason,
            'until' => $until,
            'count_at_snooze' => (int) ($entry['count'] ?? 0),
        ]);
    }

    /** Create a labelled sample project to explore (once). */
    public function createSampleProject(\App\Services\OnboardingService $onboarding): void
    {
        $user = auth()->user();
        abort_unless($user->hasPermission('projects.create'), 403);
        if ($onboarding->hasSample($user)) {
            session()->flash('message', __('You already have a sample project.'));

            return;
        }

        $project = $onboarding->createSample($user);
        session()->flash('message', __('Sample project created. Open it to try pricing and review.'));
        $this->redirectRoute('projects.show', $project);
    }

    /** Rebuild the dashboard from current data (the Today queue's "Refresh" button). */
    public function refreshQueue(): void
    {
        $this->mount();
    }

    public function mount(): void
    {
        $user = auth()->user();
        $organisationId = $user?->organisation_id;

        // Members only see projects they are assigned to; administrators see the
        // whole organisation (Project::accessibleTo encodes that boundary).
        $this->projectsCount = Project::accessibleTo($user)->count();

        $this->boqsCount = Boq::query()
            ->whereHas('project', fn ($project) => $project->accessibleTo($user))
            ->count();

        $this->hardwarePricesCount = HardwarePrice::query()
            ->visibleTo($organisationId)
            ->where('is_active', true)
            ->count();

        $this->subscription = app(SubscriptionService::class)
            ->currentSubscription($user, $organisationId);

        $this->recentProjects = Project::accessibleTo($user)
            ->withCount('boqs')
            ->latest()
            ->limit(5)
            ->get(['id', 'name', 'code', 'status', 'progress', 'start_date', 'expected_completion_date', 'contract_value', 'currency']);

        $this->refreshedAt = now()->toIso8601String();
    }

    public function render(TodayQueue $queue)
    {
        $all = $queue->entries(auth()->user());
        $today = $all->whereNull('snooze')->values();

        $onboarding = app(\App\Services\OnboardingService::class);
        $checklist = $onboarding->checklist(auth()->user());

        return view('livewire.dashboard', [
            'checklist' => collect($checklist)->every('done') ? null : $checklist,
            'canCreateSample' => auth()->user()->hasPermission('projects.create') && ! $onboarding->hasSample(auth()->user()),
            'today' => $today,
            'snoozed' => $all->whereNotNull('snooze')->values(),
            'todaySummary' => $queue->summary($today),
        ]);
    }
}
