<?php

namespace App\Services;

use App\Models\Boq;
use App\Models\BoqItem;
use App\Models\Project;
use App\Models\User;
use App\Support\Regional;
use Illuminate\Support\Facades\DB;

/**
 * "Getting started" for new workspaces: a checklist worked out from real data
 * (nothing to tick by hand) and an optional sample project to explore.
 */
class OnboardingService
{
    /** Sample projects are recognised by this code prefix. */
    public const SAMPLE_PREFIX = 'SAMPLE-';

    /**
     * @return list<array{key: string, label: string, hint: string, done: bool, url: ?string}>
     */
    public function checklist(User $user): array
    {
        $projects = Project::accessibleTo($user);
        $boqs = Boq::visibleTo($user);
        $items = BoqItem::query()->whereIn('boq_id', Boq::visibleTo($user)->select('boqs.id'));

        $steps = [
            ['key' => 'project', 'label' => __('Create a project'), 'hint' => __('Set the client, location and completion date.'),
                'done' => (clone $projects)->exists(), 'url' => $user->hasPermission('projects.create') ? route('projects.create') : null],
            ['key' => 'boq', 'label' => __('Upload a BOQ'), 'hint' => __('Excel, CSV, PDF or a photo of a bill of quantities.'),
                'done' => (clone $boqs)->exists(), 'url' => route('boqs.create')],
            ['key' => 'price', 'label' => __('Get suggested prices'), 'hint' => __('Open the BOQ and press "Generate BOQ" to price its items.'),
                'done' => (clone $items)->whereNotNull('ai_suggested_rate')->where('ai_suggested_rate', '>', 0)->exists(), 'url' => route('boqs.index')],
            ['key' => 'approve', 'label' => __('Review and approve rates'), 'hint' => __('Check each suggested rate, then approve it.'),
                'done' => (clone $items)->where('status', 'approved')->exists(), 'url' => route('boqs.index')],
            ['key' => 'branding', 'label' => __('Add your company details'), 'hint' => __('Your name and logo appear on BOQ PDFs.'),
                'done' => (bool) $user->companyProfile?->company_name, 'url' => route('profile.edit')],
        ];

        if ($user->organisation_id !== null) {
            $steps[] = ['key' => 'team', 'label' => __('Invite your team'), 'hint' => __('Give colleagues access to the projects they work on.'),
                'done' => DB::table('invitations')->where('organisation_id', $user->organisation_id)->exists()
                    || User::where('organisation_id', $user->organisation_id)->whereKeyNot($user->id)->exists(),
                'url' => route('team.index')];
        }

        return $steps;
    }

    public function hasSample(User $user): bool
    {
        return Project::accessibleTo($user)->where('code', 'like', self::SAMPLE_PREFIX.'%')->exists();
    }

    /** A small sample project with one BOQ and a few items, clearly labelled. */
    public function createSample(User $user): Project
    {
        return DB::transaction(function () use ($user): Project {
            $currency = Regional::currency();
            $project = Project::createForUser($user, [
                'name' => __('Sample project — 3-bedroom house'),
                'code' => self::SAMPLE_PREFIX.strtoupper(substr(md5((string) $user->id.microtime()), 0, 4)),
                'client' => __('Sample client'),
                'location' => 'Kampala',
                'country' => 'UG',
                'project_type' => 'building_construction',
                'currency' => $currency,
                'status' => 'active',
                'start_date' => now()->toDateString(),
                'expected_completion_date' => now()->addMonths(4)->toDateString(),
            ]);

            $boq = Boq::create([
                'project_id' => $project->id,
                'organisation_id' => $project->organisation_id,
                'name' => __('Sample BOQ — substructure'),
                'currency' => $currency,
                'status' => 'under_review',
                'source_type' => 'manual',
                'metadata' => ['sample' => true],
            ]);

            $lines = [
                ['A1', 'Excavate trench for strip foundation, average 1.0 m deep', 'm3', 42, 18000, 21500],
                ['A2', 'Plain concrete class 15 in foundation blinding, 50 mm thick', 'm2', 60, 9500, null],
                ['A3', 'Reinforced concrete class 25 in strip footing', 'm3', 14, 520000, 548000],
                ['A4', 'High tensile steel reinforcement bars, Y12', 'kg', 850, 5200, 5600],
                ['A5', 'Hardcore filling, 200 mm thick, compacted', 'm2', 95, 14000, 15200],
            ];
            foreach ($lines as [$code, $description, $unit, $quantity, $estimate, $suggested]) {
                BoqItem::create([
                    'boq_id' => $boq->id,
                    'item_code' => $code,
                    'description' => $description,
                    'original_language' => 'en',
                    'unit' => $unit,
                    'quantity' => $quantity,
                    'original_rate' => $estimate,
                    'ai_suggested_rate' => $suggested,
                    'amount' => round($quantity * $estimate, 2),
                    'currency' => $currency,
                    'status' => 'pending',
                    'pricing_source' => $suggested ? 'sample' : null,
                ]);
            }

            return $project;
        });
    }
}
