<?php

namespace App\Services;

use App\Models\Boq;
use App\Models\BoqItem;
use App\Models\User;
use App\Support\Activity;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Creates an authorised revision of a BOQ: a full copy (sections, items, rates)
 * with the next version number, open for review again. The original BOQ is left
 * exactly as it was, so its approved rates and signed documents stay intact.
 *
 * In the copy, each approved rate becomes the reviewed rate (still needing
 * approval), so a revision starts from what was approved.
 */
class BoqRevisionService
{
    public function __construct(private BoqSpreadsheetImporter $spreadsheets) {}

    public function create(Boq $boq, User $user, string $reason): Boq
    {
        if (! empty($boq->metadata['superseded_by'])) {
            throw ValidationException::withMessages(['revision' => __('This BOQ already has a newer revision. Revise the latest version instead.')]);
        }

        return DB::transaction(function () use ($boq, $user, $reason): Boq {
            $version = self::nextVersion((string) $boq->version);

            $revision = $boq->replicate(['company_snapshot', 'reference']);
            // References are unique: the revision keeps the original's with its version.
            $revision->reference = $boq->reference ? mb_substr($boq->reference, 0, 180).'-v'.$version : null;
            $revision->fill([
                'version' => $version,
                'status' => 'under_review',
                'metadata' => array_merge(
                    array_diff_key($boq->metadata ?? [], array_flip(['superseded_by', 'superseded_at', 'estimates_uploaded_at'])),
                    ['revision_of' => $boq->id, 'revision_reason' => $reason, 'revised_by' => $user->id, 'revised_at' => now()->toIso8601String()],
                ),
            ]);
            $revision->owner_id = $boq->owner_id;
            $revision->company_snapshot = $boq->company_snapshot;
            $revision->save();

            [$facilityMap, $billMap, $elementMap, $subMap] = $this->copySections($boq, $revision);

            $boq->items()->orderBy('id')->chunkById(500, function ($items) use ($revision, $facilityMap, $billMap, $elementMap, $subMap): void {
                foreach ($items as $item) {
                    /** @var BoqItem $item */
                    $copy = $item->replicate(['pricing_job_id', 'batch_number']);
                    $copy->boq_id = $revision->id;
                    $copy->facility_id = $facilityMap[$item->facility_id] ?? null;
                    $copy->bill_id = $billMap[$item->bill_id] ?? null;
                    $copy->element_id = $elementMap[$item->element_id] ?? null;
                    $copy->sub_element_id = $subMap[$item->sub_element_id] ?? null;

                    if ($item->status === 'approved') {
                        $copy->reviewed_rate = $item->approved_rate;
                        $copy->reviewed_by = $item->approved_by;
                        $copy->reviewed_at = $item->approved_at;
                        $copy->status = 'reviewed';
                    }
                    $copy->approved_rate = null;
                    $copy->approved_by = null;
                    $copy->approved_at = null;
                    // Keep the amount as it was; it is recalculated when the item is approved again.
                    $copy->saveQuietly();
                }
            });

            $this->spreadsheets->buildSummaries($revision);

            $boq->update(['metadata' => array_merge($boq->metadata ?? [], ['superseded_by' => $revision->id, 'superseded_at' => now()->toIso8601String()])]);

            Activity::record('boq.revision_created', $revision, Activity::boqRef($revision->id), ['version' => $boq->version], ['version' => $version, 'reason' => $reason, 'revision_of' => $boq->id], $boq->organisation_id);
            Activity::record('boq.revised', $boq, Activity::boqRef($boq->id), null, ['version' => $version, 'reason' => $reason, 'revision_id' => $revision->id], $boq->organisation_id);

            return $revision;
        });
    }

    /** "1.0" → "2.0", "2" → "3", "Rev A" → "Rev A.1". */
    public static function nextVersion(string $version): string
    {
        $version = trim($version);
        if (preg_match('/^(\d+)(?:\.\d+)?$/', $version, $m)) {
            return ((int) $m[1] + 1).'.0';
        }

        return ($version === '' ? '1' : $version).'.1';
    }

    /** @return array{0: array<int,int>, 1: array<int,int>, 2: array<int,int>, 3: array<int,int>} */
    private function copySections(Boq $boq, Boq $revision): array
    {
        $facilityMap = $billMap = $elementMap = $subMap = [];

        foreach ($boq->facilities()->with('bills.elements.subElements')->get() as $facility) {
            $newFacility = $facility->replicate();
            $newFacility->boq_id = $revision->id;
            $newFacility->save();
            $facilityMap[$facility->id] = $newFacility->id;

            foreach ($facility->bills as $bill) {
                $newBill = $bill->replicate();
                $newBill->facility_id = $newFacility->id;
                $newBill->save();
                $billMap[$bill->id] = $newBill->id;

                foreach ($bill->elements as $element) {
                    $newElement = $element->replicate();
                    $newElement->bill_id = $newBill->id;
                    $newElement->save();
                    $elementMap[$element->id] = $newElement->id;

                    foreach ($element->subElements as $sub) {
                        $newSub = $sub->replicate();
                        $newSub->element_id = $newElement->id;
                        $newSub->save();
                        $subMap[$sub->id] = $newSub->id;
                    }
                }
            }
        }

        return [$facilityMap, $billMap, $elementMap, $subMap];
    }
}
