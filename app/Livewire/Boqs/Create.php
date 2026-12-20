<?php

namespace App\Livewire\Boqs;

use App\Models\Boq;
use App\Models\Project;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithFileUploads;

#[Layout('layouts.app')]
class Create extends Component
{
    use WithFileUploads;

    public $projectId = null;

    public ?string $name = null;

    public $file = null;

    public $projects;

    public function mount(): void
    {
        $user = auth()->user();

        $this->projects = Project::query()
            ->accessibleTo($user)
            ->orderBy('name')
            ->get(['id', 'name', 'code']);

        // "Add BOQ" on a project page links here with ?project=<id>.
        $requested = (int) request()->query('project', 0);

        if ($requested > 0 && $this->projects->contains('id', $requested)) {
            $this->projectId = $requested;
        }
    }

    public function save(): void
    {
        $validated = $this->validate([
            'projectId' => ['required', 'exists:projects,id'],
            'file' => \App\Services\BoqUploadNormalizer::rules(),
            'name' => ['nullable', 'string', 'max:255'],
        ]);

        $user = auth()->user();
        $project = Project::findOrFail($validated['projectId']);

        // Same boundary as BoqPolicy: members upload only to projects they are assigned to.
        abort_unless($project->isAccessibleTo($user), 403);

        // Detect the real format and convert it to a standard one (.xlsx, .csv, .pdf, .jpg/.png).
        $stored = app(\App\Services\BoqUploadNormalizer::class)->store($this->file, "boqs/{$project->id}");

        $boq = Boq::create([
            'project_id' => $project->id,
            'organisation_id' => $project->organisation_id,
            'name' => ($validated['name'] ?? null) ?: pathinfo($this->file->getClientOriginalName(), PATHINFO_FILENAME),
            'currency' => $project->currency ?: \App\Support\Regional::currency(),
            'status' => 'uploaded',
            'source_type' => $stored['source_type'],
            'source_file_path' => $stored['path'],
        ]);

        session()->flash('status', $this->importNow($boq, $user));

        $this->redirectRoute('boqs.show', $boq);
    }

    /**
     * The BOQ items are read straight away, using one BOQ import from the plan
     * (the same as the API's process endpoint): spreadsheets directly, PDFs and
     * photos with the configured AI provider.
     */
    private function importNow(Boq $boq, $user): string
    {
        $gate = app(\App\Services\EntitlementGate::class);
        $allowance = $gate->find($user, 'boq.import.excel', 'boq_imports');

        if (! $user->isSuperAdmin() && ! $allowance) {
            return 'BOQ uploaded, but your plan has no BOQ imports left. Upgrade or buy a top-up, then press "Generate BOQ".';
        }

        $started = microtime(true);
        $record = fn (string $action, array $values) => \App\Support\Activity::record($action, $boq, \App\Support\Activity::boqRef($boq->id), null,
            $values + ['kind' => 'boq_upload', 'duration_ms' => (int) round((microtime(true) - $started) * 1000)], $boq->organisation_id);

        try {
            set_time_limit(300);
            $count = app(\App\Services\BoqExtractionService::class)->extract($boq)['count'];
        } catch (\Illuminate\Validation\ValidationException $e) {
            $record('import.failed', ['reason' => 'unreadable']);

            return 'BOQ uploaded, but the items could not be read: '.collect($e->errors())->flatten()->first();
        } catch (\Throwable $e) {
            report($e);
            $record('import.failed', ['reason' => 'error']);

            return 'BOQ uploaded, but the items could not be read. Check the file layout and try "Generate BOQ".';
        }

        if ($count === 0) {
            $record('import.failed', ['reason' => 'no_rows']);

            return 'BOQ uploaded, but no item rows were found. Check that the sheet has Description, Unit, Quantity and Rate columns.';
        }

        $record('import.completed', ['rows' => $count]);

        $boq->update(['status' => 'under_review']);

        if ($allowance) {
            $gate->consume($allowance, 'boq_imports');
        }

        return "BOQ uploaded and {$count} item(s) imported. Press \"Generate BOQ\" to price them.";
    }

    public function render()
    {
        return view('livewire.boqs.create');
    }
}
