<?php

namespace App\Services;

use App\Models\Boq;
use Illuminate\Validation\ValidationException;

class BoqExtractionService
{
    public function __construct(
        private readonly BoqSpreadsheetImporter $spreadsheetImporter,
        private readonly BoqDocumentExtractionService $documentExtractor,
    ) {}

    /**
     * @return array{count: int, warnings: list<string>, provider: string}
     */
    public function extract(Boq $boq): array
    {
        // Re-extracting replaces every item; approved rates must never be discarded that way.
        if ($boq->items()->where('status', 'approved')->exists()) {
            throw ValidationException::withMessages([
                'boq' => 'This BOQ has approved items, so it cannot be re-imported. Create a BOQ revision, or upload the updated file as a new BOQ.',
            ]);
        }

        return match ($boq->source_type) {
            'excel' => [
                'count' => $this->spreadsheetImporter->import($boq),
                'warnings' => [],
                'provider' => 'spreadsheet',
            ],
            'pdf', 'scan' => $this->documentExtractor->extract($boq),
            default => throw ValidationException::withMessages([
                'boq' => 'Only Excel, CSV, PDF, and image BOQs can be generated automatically.',
            ]),
        };
    }
}
