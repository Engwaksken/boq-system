<?php

namespace App\Services;

use App\Models\Boq;
use App\Models\BoqItem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Applies a file of estimated prices (one rate per BOQ item) to a BOQ.
 *
 * Rows are matched to items by the "ID" column from the template, then by
 * item code, then by description. The rate becomes the item's estimate
 * (original_rate) and its amount is recalculated.
 *
 * Reading and applying are separate so the web page can preview the changes
 * first. Approved items are never changed: their approved rate and amount stay
 * as approved until an authorised revision.
 */
class BoqEstimateImporter
{
    private const MAX_ROWS = 10000;

    private const HEADER_SCAN_ROWS = 40;

    public function __construct(
        private BoqUploadNormalizer $normalizer,
        private BoqSpreadsheetImporter $spreadsheets,
    ) {}

    /** CSV template listing the BOQ's items with an empty "Estimated Rate" column. */
    public function template(Boq $boq): string
    {
        $out = fopen('php://temp', 'r+');
        fputcsv($out, ['ID', 'Item', 'Description', 'Unit', 'Quantity', 'Estimated Rate'], ',', '"', '');

        $boq->items()->orderBy('id')->each(function (BoqItem $item) use ($out): void {
            fputcsv($out, \App\Support\CsvSafe::row([
                $item->id,
                $item->item_code,
                $item->description,
                $item->unit,
                (float) $item->quantity,
                $item->original_rate !== null ? (float) $item->original_rate : '',
            ]), ',', '"', '');
        });

        rewind($out);
        $csv = "\xEF\xBB\xBF".stream_get_contents($out);
        fclose($out);

        return $csv;
    }

    /**
     * Read and apply in one step (the API).
     *
     * @return array{updated: int, unchanged: int, locked: int, unmatched: array<int, string>, rows: int}
     *
     * @throws ValidationException
     */
    public function import(Boq $boq, UploadedFile $file): array
    {
        $plan = $this->read($boq, $file);

        return $this->apply($boq, $plan['rates']) + ['unmatched' => $plan['unmatched'], 'rows' => $plan['rows']];
    }

    /**
     * What applying the plan would do, item by item, without saving anything.
     *
     * @param  array<int, float>  $rates  item id => estimated rate
     * @return array{changes: list<array{id: int, item_code: ?string, description: string, old: ?float, new: float}>, unchanged: int, locked: int}
     */
    public function preview(Boq $boq, array $rates): array
    {
        $changes = [];
        $unchanged = 0;
        $locked = 0;

        $boq->items()->whereKey(array_keys($rates))->orderBy('id')
            ->get(['id', 'item_code', 'description', 'original_rate', 'status'])
            ->each(function (BoqItem $item) use ($rates, &$changes, &$unchanged, &$locked): void {
                $rate = (float) $rates[$item->id];
                if ($item->status === 'approved') {
                    $locked++;
                } elseif ($this->sameRate($item->original_rate, $rate)) {
                    $unchanged++;
                } else {
                    $changes[] = [
                        'id' => $item->id,
                        'item_code' => $item->item_code,
                        'description' => (string) $item->description,
                        'old' => $item->original_rate !== null ? (float) $item->original_rate : null,
                        'new' => $rate,
                    ];
                }
            });

        return compact('changes', 'unchanged', 'locked');
    }

    /**
     * Read the estimates file into a plan (item id => rate) without saving anything.
     *
     * @return array{rates: array<int, float>, unmatched: array<int, string>, rows: int}
     *
     * @throws ValidationException
     */
    public function read(Boq $boq, UploadedFile $file): array
    {
        $stored = $this->normalizer->store($file, "boq-estimates/{$boq->id}");

        if (! in_array($stored['extension'], ['xlsx', 'csv'], true)) {
            Storage::delete($stored['path']);
            throw ValidationException::withMessages(['file' => 'Upload the estimated prices as an Excel (.xlsx) or CSV file.']);
        }

        $items = $boq->items()->get(['id', 'item_code', 'description', 'quantity', 'original_rate']);
        if ($items->isEmpty()) {
            Storage::delete($stored['path']);
        }
        if ($items->isEmpty()) {
            throw ValidationException::withMessages(['file' => 'This BOQ has no items yet. Import the BOQ items first.']);
        }

        $byId = $items->keyBy('id');
        $byCode = $items->filter(fn ($i) => $i->item_code !== null && $i->item_code !== '')
            ->groupBy(fn ($i) => $this->key($i->item_code));
        $byDescription = $items->groupBy(fn ($i) => $this->key($i->description));

        $rates = [];
        $unmatched = [];
        $rows = 0;

        $reader = $this->spreadsheets->readerFor(Storage::path($stored['path']));

        try {
            $reader->open(Storage::path($stored['path']));

            foreach ($reader->getSheetIterator() as $sheet) {
                $columns = null;
                $scanned = 0;

                foreach ($sheet->getRowIterator() as $row) {
                    $values = array_map(fn ($cell) => $this->spreadsheets->getCellValue($cell), $row->getCells());

                    if ($columns === null) {
                        if (++$scanned > self::HEADER_SCAN_ROWS) {
                            break;
                        }
                        $columns = $this->detectColumns($values);
                        continue;
                    }

                    $cell = fn (string $key) => isset($columns[$key]) ? trim((string) ($values[$columns[$key]] ?? '')) : '';
                    $rate = $this->number($cell('rate'));
                    if ($rate === null) {
                        continue; // no estimate on this row
                    }

                    if (++$rows > self::MAX_ROWS) {
                        throw ValidationException::withMessages(['file' => 'The file has too many rows.']);
                    }

                    $item = $this->match($cell('id'), $cell('item'), $cell('description'), $byId, $byCode, $byDescription, $rates);
                    if ($item === null) {
                        $label = $cell('description') ?: $cell('item') ?: $cell('id');
                        if (count($unmatched) < 50 && $label !== '') {
                            $unmatched[] = mb_substr($label, 0, 120);
                        }
                        continue;
                    }

                    $rates[$item->id] = $rate;
                }

                if ($columns !== null) {
                    break; // the first sheet with a rate column holds the estimates
                }
            }
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);
            throw ValidationException::withMessages(['file' => 'The estimated prices file could not be read. Save it as .xlsx or .csv and try again.']);
        } finally {
            try {
                $reader->close();
            } catch (Throwable) {
            }
            // The estimates are copied onto the items: the file itself is not kept.
            Storage::delete($stored['path']);
        }

        if ($rows === 0) {
            throw ValidationException::withMessages(['file' => 'No estimated rates were found. Use the template, or add a column named "Estimated Rate" (or "Rate") with a Description or Item column.']);
        }

        return ['rates' => $rates, 'unmatched' => $unmatched, 'rows' => $rows];
    }

    /**
     * Save a plan: each changed, unapproved item gets the new estimate. Saved
     * through the model so every change is recorded in the item's price history.
     *
     * @param  array<int, float>  $rates  item id => estimated rate
     * @return array{updated: int, unchanged: int, locked: int}
     */
    public function apply(Boq $boq, array $rates): array
    {
        $updated = 0;
        $unchanged = 0;
        $locked = 0;

        DB::transaction(function () use ($boq, $rates, &$updated, &$unchanged, &$locked): void {
            $items = $boq->items()->whereKey(array_keys($rates))->lockForUpdate()->get();

            foreach ($items as $item) {
                $rate = (float) $rates[$item->id];
                if ($item->status === 'approved') {
                    $locked++;

                    continue;
                }
                if ($this->sameRate($item->original_rate, $rate)) {
                    $unchanged++;

                    continue;
                }

                $item->original_rate = $rate;
                if ($item->approved_rate === null) {
                    $item->amount = round((float) $item->quantity * $rate, 2);
                }
                $item->save();
                $updated++;
            }

            $boq->summaries()->delete();
            $this->spreadsheets->buildSummaries($boq);

            $metadata = $boq->metadata ?? [];
            $metadata['estimates_uploaded_at'] = now()->toIso8601String();
            $boq->update(['metadata' => $metadata]);
        });

        return compact('updated', 'unchanged', 'locked');
    }

    private function sameRate(mixed $current, float $rate): bool
    {
        return $current !== null && abs((float) $current - $rate) < 0.005;
    }

    /**
     * @return array<string, int>|null
     */
    private function detectColumns(array $values): ?array
    {
        $columns = [];

        foreach ($values as $index => $value) {
            $name = trim(preg_replace('/\s+/', ' ', preg_replace('/[^A-Z ]/', ' ', preg_replace('/\(.*?\)/', ' ', strtoupper((string) $value)) ?? '') ?? '') ?? '');

            $key = match (true) {
                $name === 'ID' || $name === 'ITEM ID' => 'id',
                (bool) preg_match('/^(ESTIMATED|ESTIMATE|EST)( UNIT)? (RATE|PRICE|COST)$|^(ESTIMATE|ESTIMATED RATE)$|^(UNIT RATE|RATE|UNIT PRICE|PRICE)$/', $name) => 'rate',
                (bool) preg_match('/^(ITEM )?(DESCRIPTION|DESC|PARTICULARS)\b/', $name) => 'description',
                (bool) preg_match('/^(ITEM|ITEM NO|ITEM CODE|CODE|REF|NO)$/', $name) => 'item',
                default => null,
            };

            // Prefer an "Estimated ..." column over a plain "Rate" one.
            if ($key === 'rate' && isset($columns['rate']) && ! str_starts_with($name, 'EST')) {
                continue;
            }
            if ($key !== null && ($key === 'rate' || ! isset($columns[$key]))) {
                $columns[$key] = $index;
            }
        }

        $identifies = isset($columns['id']) || isset($columns['item']) || isset($columns['description']);

        return isset($columns['rate']) && $identifies ? $columns : null;
    }

    private function match(string $id, string $code, string $description, $byId, $byCode, $byDescription, array $taken): ?BoqItem
    {
        if ($id !== '' && ctype_digit($id) && $byId->has((int) $id)) {
            return $byId[(int) $id];
        }

        // Codes and descriptions can repeat: take the first item not matched yet.
        foreach ([[$byCode, $code], [$byDescription, $description]] as [$index, $value]) {
            if ($value === '') {
                continue;
            }
            $candidates = $index->get($this->key($value));
            if ($candidates) {
                return $candidates->first(fn ($item) => ! isset($taken[$item->id])) ?? $candidates->first();
            }
        }

        return null;
    }

    private function key(?string $value): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string) $value) ?? ''));
    }

    private function number(string $value): ?float
    {
        $text = preg_replace('/\/=|\b(UGX|USH|USHS|KES|KSH|TZS|RWF|USD|EUR|SHS?)\b|[$€£\s,]/iu', '', trim($value)) ?? '';

        return $text !== '' && is_numeric($text) && (float) $text >= 0 ? (float) $text : null;
    }
}
