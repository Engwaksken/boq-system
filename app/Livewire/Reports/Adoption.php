<?php

namespace App\Livewire\Reports;

use App\Services\AdoptionMetrics;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Adoption measures for the pilot (roadmap 07), for organisation administrators.
 * Worked out from recorded activity; no BOQ contents are used.
 */
#[Layout('layouts.app')]
class Adoption extends Component
{
    use \App\Livewire\Concerns\ExportsTables;

    #[Url(except: '30')]
    public string $period = '30';

    public function boot(): void
    {
        $user = auth()->user();
        abort_unless($user?->hasPermission('reports.view') && ($user->isSuperAdmin() || $user->hasAnyRole(['administrator', 'admin'])), 403);
    }

    public function updatedPeriod(): void
    {
        if (! in_array($this->period, ['7', '30', '90'], true)) {
            $this->period = '30';
        }
    }

    protected function exportTitle(): string
    {
        return __('Adoption measures');
    }

    public function render(AdoptionMetrics $metrics)
    {
        return view('livewire.reports.adoption', [
            'rows' => $metrics->forOrganisation(auth()->user()->organisation_id, (int) $this->period),
        ]);
    }
}
