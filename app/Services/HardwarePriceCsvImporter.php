<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\HardwarePrice;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use SplFileObject;
use Throwable;

class HardwarePriceCsvImporter
{
    public const MAX_FILE_BYTES =
        5 * 1024 * 1024;

    public const MAX_ROWS = 5000;

    public const MAX_COLUMNS = 17;

    public const MAX_CELL_BYTES = 2000;

    private const REQUIRED_COLUMNS = [
        'item_name',
        'category',
        'unit',
        'price',
        'currency',
        'supplier',
    ];

    private const ACCEPTED_COLUMNS = [
        'item_name',
        'brand',
        'category',
        'price_type',
        'specification',
        'unit',
        'price',
        'currency',
        'supplier',
        'location',
        'source_url',
        'source_reference',
        'fetched_at',
        'is_active',
        'material_code',
        'valid_until',
        'tax_inclusive',
        'delivery_terms',
    ];

    public function __construct(
        private HardwarePriceManager $manager
    ) {
    }

    /**
     * Import, or with $dryRun only work out what would happen (nothing is saved).
     * Rows listed in $skipRows are left out on purpose.
     *
     * @param  list<int>  $skipRows
     */
    public function import(
        string $path,
        ?int $organisationId,
        bool $dryRun = false,
        array $skipRows = [],
    ): array {
        if (
            ! is_file($path)
            || filesize($path)
                > self::MAX_FILE_BYTES
        ) {
            throw new RuntimeException(
                'The CSV file is missing or exceeds the 5 MB limit.'
            );
        }

        $result = [
            'created' => 0,
            'updated' => 0,
            'skipped' => 0,
            'errors' => [],
            // Per-row plan for the preview: row, item, action, old and new price.
            'rows' => [],
        ];

        $file =
            new SplFileObject(
                $path,
                'r'
            );

        $file->setFlags(
            SplFileObject::READ_CSV
            | SplFileObject::DROP_NEW_LINE
        );

        $header =
            $this->readHeader(
                $file
            );

        foreach (
            self::REQUIRED_COLUMNS
            as $column
        ) {
            if (
                ! in_array(
                    $column,
                    $header,
                    true
                )
            ) {
                throw new RuntimeException(
                    "Missing required CSV column: {$column}."
                );
            }
        }

        $rowNumber = 1;

        while (
            ! $file->eof()
        ) {
            $values =
                $file->fgetcsv();

            $rowNumber++;

            if (
                $values === false
                || $values === [null]
                || $this->isBlank(
                    $values
                )
            ) {
                $result['skipped']++;

                continue;
            }

            if (
                $rowNumber
                > self::MAX_ROWS + 1
            ) {
                throw new RuntimeException(
                    'The CSV exceeds the 5,000 data row limit.'
                );
            }

            if (
                count($values)
                    > self::MAX_COLUMNS
                || count($values)
                    !== count($header)
            ) {
                $result['errors'][] = [
                    'row' => $rowNumber,
                    'message' =>
                        'Column count does not match the header.',
                ];

                continue;
            }

            if (
                collect($values)
                    ->contains(
                        fn ($value) =>
                            strlen(
                                (string) $value
                            )
                            > self::MAX_CELL_BYTES
                    )
            ) {
                $result['errors'][] = [
                    'row' => $rowNumber,
                    'message' =>
                        'A cell exceeds the 2,000 character limit.',
                ];

                continue;
            }

            $row =
                array_combine(
                    $header,
                    $values
                );

            $attributes =
                array_intersect_key(
                    $row,
                    array_flip(
                        self::ACCEPTED_COLUMNS
                    )
                );

            $attributes['price_type'] =
                trim(
                    (string) (
                        $attributes['price_type']
                        ?? HardwarePrice::TYPE_HARDWARE
                    )
                );

            if (
                $attributes['price_type']
                === ''
            ) {
                $attributes['price_type'] =
                    HardwarePrice::TYPE_HARDWARE;
            }

            $attributes['fetched_at'] =
                $attributes['fetched_at']
                ?? null;

            $attributes['fetched_at'] =
                $attributes['fetched_at']
                    ?: Carbon::now()
                        ->toDateTimeString();

            $attributes['is_active'] =
                $this->parseBoolean(
                    $attributes['is_active']
                    ?? '1'
                );

            // Tax basis is optional: blank means "not stated", not "excluded".
            if (array_key_exists('tax_inclusive', $attributes)) {
                $attributes['tax_inclusive'] = trim((string) $attributes['tax_inclusive']) === ''
                    ? null
                    : $this->parseBoolean($attributes['tax_inclusive']);
            }

            if (in_array($rowNumber, $skipRows, true)) {
                $result['skipped']++;

                continue;
            }

            try {
                $existing =
                    $this->findExisting(
                        $organisationId,
                        $attributes
                    );

                if (
                    $existing
                    && ! $this->hasChanges(
                        $existing,
                        $attributes
                    )
                ) {
                    $result['skipped']++;

                    continue;
                }

                if ($dryRun) {
                    $this->manager->check($attributes);
                    $result[$existing ? 'updated' : 'created']++;
                    if (count($result['rows']) < 500) {
                        $result['rows'][] = [
                            'row' => $rowNumber,
                            'item' => (string) ($attributes['item_name'] ?? ''),
                            'supplier' => (string) ($attributes['supplier'] ?? ''),
                            'action' => $existing ? 'update' : 'create',
                            'old_price' => $existing ? (float) $existing->price : null,
                            'new_price' => is_numeric($attributes['price'] ?? null) ? (float) $attributes['price'] : null,
                        ];
                    }

                    continue;
                }

                if ($existing) {
                    $this->manager->update(
                        $organisationId,
                        $existing,
                        $attributes
                    );

                    $result['updated']++;
                } else {
                    $this->manager->create(
                        $organisationId,
                        $attributes
                    );

                    $result['created']++;
                }
            } catch (
                ValidationException $exception
            ) {
                $result['errors'][] = [
                    'row' =>
                        $rowNumber,

                    'column' => array_key_first($exception->errors()),

                    'item' => (string) ($attributes['item_name'] ?? ''),

                    'message' =>
                        collect(
                            $exception->errors()
                        )
                            ->flatten()
                            ->first()
                        ?? 'The row is invalid.',
                ];
            } catch (Throwable) {
                $result['errors'][] = [
                    'row' =>
                        $rowNumber,

                    'message' =>
                        'The row could not be imported.',
                ];
            }
        }

        return $result;
    }

    /** Correction file: each rejected row with its column and the reason, to fix and import again. */
    public static function errorsCsv(array $errors): string
    {
        $out = fopen('php://temp', 'r+');
        fputcsv($out, ['row', 'item_name', 'column', 'error'], ',', '"', '');
        foreach ($errors as $error) {
            fputcsv($out, \App\Support\CsvSafe::row([$error['row'] ?? '', $error['item'] ?? '', $error['column'] ?? '', $error['message'] ?? '']), ',', '"', '');
        }
        rewind($out);
        $csv = "\xEF\xBB\xBF".stream_get_contents($out);
        fclose($out);

        return $csv;
    }

    /** Field guide for the template: column, required, meaning, example. */
    public static function fieldGuide(): array
    {
        return [
            ['item_name', 'yes', 'Material or product name', 'Portland Cement'],
            ['price', 'yes', 'Price per unit, numbers only', '38000'],
            ['currency', 'yes', '3-letter currency code', 'UGX'],
            ['supplier', 'yes', 'Shop, factory or supplier name', 'Hima Cement Depot'],
            ['category', 'yes', 'Category', 'Cement'],
            ['unit', 'yes', 'Unit the price is for (kg, m, m2, m3, each, bag, litre...)', 'bag'],
            ['specification', 'no', 'Size or grade; a bag or tin size here (e.g. 50kg) lets prices be compared per kg', '42.5N 50kg'],
            ['brand', 'no', 'Brand', 'Hima'],
            ['price_type', 'no', 'hardware or factory (default hardware)', 'factory'],
            ['location', 'no', 'Town or area', 'Kampala'],
            ['material_code', 'no', 'Your own code for the material', 'CEM-42.5-50'],
            ['valid_until', 'no', 'Date the quote expires (YYYY-MM-DD)', '2026-12-31'],
            ['tax_inclusive', 'no', 'yes if the price includes tax, no if not, blank if unknown', 'yes'],
            ['delivery_terms', 'no', 'Delivery terms', 'Delivered within Kampala'],
            ['source_url', 'no', 'Web page the price came from', 'https://example.com/cement'],
            ['source_reference', 'no', 'Quotation number or price list', 'Quote 1043'],
            ['fetched_at', 'no', 'Date of the price (default now)', '2026-12-01'],
            ['is_active', 'no', 'yes or no (default yes)', 'yes'],
        ];
    }

    private function readHeader(
        SplFileObject $file
    ): array {
        $header =
            $file->fgetcsv();

        if (
            $header === false
            || $header === [null]
            || count($header)
                > self::MAX_COLUMNS
        ) {
            throw new RuntimeException(
                'The CSV header is missing or has too many columns.'
            );
        }

        $header =
            array_map(
                fn ($value) =>
                    strtolower(
                        trim(
                            (string) $value
                        )
                    ),
                $header
            );

        $header[0] =
            ltrim(
                $header[0],
                "\xEF\xBB\xBF"
            );

        if (
            count($header)
            !== count(
                array_unique(
                    $header
                )
            )
        ) {
            throw new RuntimeException(
                'The CSV header contains duplicate columns.'
            );
        }

        return $header;
    }

    private function findExisting(
        ?int $organisationId,
        array $attributes
    ): ?HardwarePrice {
        $query =
            HardwarePrice::query()
                ->ownedBy($organisationId);

        $allowedFields = [
            'item_name',
            'brand',
            'category',
            'price_type',
            'unit',
            'supplier',
            'location',
        ];

        foreach (
            $allowedFields
            as $field
        ) {
            $value =
                trim(
                    (string) (
                        $attributes[$field]
                        ?? ''
                    )
                );

            $value === ''
                ? $query->whereNull(
                    $field
                )
                : $query->whereRaw(
                    "LOWER({$field}) = ?",
                    [
                        mb_strtolower(
                            $value
                        ),
                    ]
                );
        }

        return $query->first();
    }

    private function hasChanges(
        HardwarePrice $price,
        array $attributes
    ): bool {
        foreach (
            self::ACCEPTED_COLUMNS
            as $field
        ) {
            if (
                ! array_key_exists(
                    $field,
                    $attributes
                )
            ) {
                continue;
            }

            $current =
                $field === 'fetched_at'
                    ? $price
                        ->fetched_at
                        ?->format(
                            'Y-m-d H:i:s'
                        )
                    : $price->{$field};

            if (
                $field === 'fetched_at'
            ) {
                try {
                    $incoming =
                        Carbon::parse(
                            $attributes[$field]
                        )->format(
                            'Y-m-d H:i:s'
                        );
                } catch (Throwable) {
                    return true;
                }
            } elseif (
                $field === 'price'
            ) {
                $current =
                    number_format(
                        (float) $current,
                        2,
                        '.',
                        ''
                    );

                $incoming =
                    is_numeric(
                        $attributes[$field]
                    )
                        ? number_format(
                            (float) $attributes[$field],
                            2,
                            '.',
                            ''
                        )
                        : $attributes[$field];
            } elseif ($field === 'valid_until') {
                $current = $price->valid_until?->toDateString();
                try {
                    $incoming = filled($attributes[$field]) ? Carbon::parse($attributes[$field])->toDateString() : null;
                } catch (Throwable) {
                    return true;
                }
            } else {
                $incoming =
                    $attributes[$field];
            }

            if (
                (string) $current
                !== (string) $incoming
            ) {
                return true;
            }
        }

        return false;
    }

    private function parseBoolean(
        mixed $value
    ): mixed {
        return match (
            strtolower(
                trim(
                    (string) $value
                )
            )
        ) {
            '1',
            'true',
            'yes',
            'y' =>
                true,

            '0',
            'false',
            'no',
            'n' =>
                false,

            default =>
                $value,
        };
    }

    private function isBlank(
        array $values
    ): bool {
        return collect(
            $values
        )->every(
            fn ($value) =>
                trim(
                    (string) $value
                ) === ''
        );
    }
}