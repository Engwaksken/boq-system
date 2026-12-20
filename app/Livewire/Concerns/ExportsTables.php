<?php

namespace App\Livewire\Concerns;

use App\Services\TableExportService;
use Illuminate\Contracts\Pagination\Paginator;

trait ExportsTables
{
    // Server-only state: clients cannot request unpaginated rendering themselves.
    protected bool $exportingTables = false;

    public function canExportTables(): bool
    {
        return true;
    }

    protected function exportPageSize(int $normalSize): int
    {
        return $this->exportingTables ? PHP_INT_MAX : $normalSize;
    }

    protected function exportViewData(): array
    {
        return app()->call([$this, 'render'])->getData();
    }

    public function exportTables(string $format)
    {
        abort_unless(auth()->check(), 401);
        if (str_starts_with(static::class, 'App\\Livewire\\Admin\\')) {
            $tenantAdminPages = [\App\Livewire\Admin\AiProviders::class, \App\Livewire\Admin\CategoriesManager::class];
            abort_unless(auth()->user()->isSuperAdmin() || (in_array(static::class, $tenantAdminPages, true) && auth()->user()->hasAnyRole(['administrator', 'admin'])), 403);
        }
        if (str_starts_with(static::class, 'App\\Livewire\\HardwarePrices\\') || static::class === \App\Livewire\SupplierRatings\Index::class) {
            abort_unless(auth()->user()->hasPermission('hardware-prices.view'), 403);
        }
        abort_unless(in_array($format, ['csv', 'pdf', 'xlsx'], true), 422);
        $definitions = config('page-exports')[static::class] ?? [];
        abort_if($definitions === [], 404);
        if (property_exists($this, 'activeTab') && isset($definitions[$this->activeTab])) {
            $definitions = [$this->activeTab => $definitions[$this->activeTab]];
        }
        $paginators = property_exists($this, 'paginators') ? $this->paginators : null;
        $page = property_exists($this, 'page') ? $this->page : null;
        try {
            $this->exportingTables = true;
            if ($paginators !== null) {
                $this->paginators = array_fill_keys(array_keys($paginators), 1);
            }
            if ($page !== null) {
                $this->page = 1;
            }
            $data = $this->exportViewData();
            $sections = [];
            foreach ($definitions as $key => $columns) {
                $source = $data[$key] ?? null;
                if ($source === null) {
                    continue;
                }
                $rows = $source instanceof Paginator ? $source->items() : $source;
                $sections[] = ['title' => __(ucwords(str_replace('_', ' ', $key))), 'columns' => $columns,
                    'rows' => collect($rows)->map(fn ($row) => array_map(fn ($field) => data_get($row, $field), array_keys($columns)))->all()];
            }
        } finally {
            $this->exportingTables = false;
            if ($paginators !== null) {
                $this->paginators = $paginators;
            }
            if ($page !== null) {
                $this->page = $page;
            }
        }
        abort_if($sections === [], 403);

        return app(TableExportService::class)->download($sections, $format, $this->exportMeta());
    }

    /** Title, company, currency and the filters in use, printed on every export. */
    protected function exportMeta(): array
    {
        $user = auth()->user();

        return [
            'title' => $this->exportTitle(),
            'company' => $user?->companyProfile?->company_name ?: $user?->organisation?->name,
            'currency' => \App\Support\Regional::currency(),
            'filters' => $this->appliedFilters(),
        ];
    }

    protected function exportTitle(): string
    {
        $title = \Illuminate\Support\Str::headline(class_basename(static::class) === 'Index'
            ? \Illuminate\Support\Str::afterLast(\Illuminate\Support\Str::beforeLast(static::class, '\\'), '\\')
            : class_basename(static::class));
        // A word like "Admin" can match a translation file (lang/en/admin.php), which returns an array.
        $translated = __($title);

        return is_string($translated) ? $translated : $title;
    }

    /**
     * Filters the user has set: every public property bound to the URL whose
     * value differs from its default.
     *
     * @return array<string, string>
     */
    protected function appliedFilters(): array
    {
        $filters = [];
        $reflection = new \ReflectionClass($this);
        $defaults = $reflection->getDefaultProperties();

        foreach ($reflection->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->getAttributes(\Livewire\Attributes\Url::class) === []) {
                continue;
            }
            $value = $property->getValue($this);
            if ($value === null || $value === '' || $value === false || $value === [] || $value === ($defaults[$property->getName()] ?? null)) {
                continue;
            }
            $filters[\Illuminate\Support\Str::headline($property->getName())] = is_array($value) ? implode(', ', $value) : (is_bool($value) ? __('Yes') : (string) $value);
        }

        return $filters;
    }
}
