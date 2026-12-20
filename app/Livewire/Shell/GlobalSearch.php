<?php

namespace App\Livewire\Shell;

use App\Models\Boq;
use App\Models\HardwarePrice;
use App\Models\Project;
use App\Models\User;
use App\Support\RecentItems;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Livewire\Component;

/**
 * Search everywhere (Ctrl+K or "/"): projects, BOQs, material prices and pages,
 * limited to what the signed-in user may open. With nothing typed it lists the
 * projects and BOQs they opened recently.
 */
class GlobalSearch extends Component
{
    public string $query = '';

    private const PER_GROUP = 5;

    public function render()
    {
        $user = auth()->user();
        $term = trim($this->query);

        return view('livewire.shell.global-search', [
            'groups' => mb_strlen($term) >= 2 ? $this->search($user, $term) : [],
            'recent' => $term === '' ? $this->recent($user) : [],
        ]);
    }

    /** @return list<array{label: string, results: list<array{label: string, sublabel: ?string, url: string, icon: string}>}> */
    private function search(User $user, string $term): array
    {
        $like = '%'.addcslashes($term, '%_\\').'%';
        $groups = [];

        $groups[] = ['label' => __('Pages and actions'), 'results' => collect($this->pages($user))
            ->filter(fn (array $page) => Str::contains(Str::lower($page['label'].' '.($page['keywords'] ?? '')), Str::lower($term)))
            ->take(self::PER_GROUP)->values()->all()];

        if ($user->hasPermission('projects.view')) {
            $groups[] = ['label' => __('Projects'), 'results' => Project::accessibleTo($user)
                ->where(fn ($q) => $q->where('name', 'like', $like)->orWhere('code', 'like', $like)->orWhere('client', 'like', $like))
                ->latest('updated_at')->limit(self::PER_GROUP)->get(['id', 'name', 'code', 'client'])
                ->map(fn (Project $p) => ['label' => $p->name, 'sublabel' => collect([$p->code, $p->client])->filter()->implode(' · ') ?: null,
                    'url' => route('projects.show', $p), 'icon' => 'fa-folder-open'])->all()];
        }

        if ($user->hasPermission('boq.view')) {
            $groups[] = ['label' => __('BOQs'), 'results' => Boq::visibleTo($user)
                ->where(fn ($q) => $q->where('boqs.name', 'like', $like)->orWhere('boqs.code', 'like', $like)->orWhere('boqs.reference', 'like', $like))
                ->with('project:id,name')->latest('boqs.updated_at')->limit(self::PER_GROUP)->get(['boqs.id', 'boqs.name', 'boqs.code', 'boqs.project_id'])
                ->map(fn (Boq $b) => ['label' => $b->name, 'sublabel' => collect([$b->code, $b->project?->name])->filter()->implode(' · ') ?: null,
                    'url' => route('boqs.show', $b), 'icon' => 'fa-file-invoice-dollar'])->all()];
        }

        if ($user->hasPermission('hardware-prices.view')) {
            $groups[] = ['label' => __('Material prices'), 'results' => HardwarePrice::query()->visibleTo($user->organisation_id)
                ->where('is_active', true)->search(addcslashes($term, '%_\\'))
                ->orderByDesc('fetched_at')->limit(self::PER_GROUP)->get(['id', 'item_name', 'brand', 'price', 'currency', 'unit', 'supplier'])
                ->map(fn (HardwarePrice $h) => ['label' => trim($h->item_name.' '.($h->brand ? '('.$h->brand.')' : '')),
                    'sublabel' => \App\Support\Format::money($h->price, $h->currency).($h->unit ? ' / '.$h->unit : '').($h->supplier ? ' · '.$h->supplier : ''),
                    'url' => route('hardware-prices.show', $h), 'icon' => 'fa-tag'])->all()];
        }

        return array_values(array_filter($groups, fn (array $group) => $group['results'] !== []));
    }

    /** Recently opened projects and BOQs the user can still open. */
    private function recent(User $user): array
    {
        $raw = collect(RecentItems::raw($user));
        $projectIds = $user->hasPermission('projects.view')
            ? Project::accessibleTo($user)->whereIn('id', $raw->where('type', 'project')->pluck('id'))->pluck('id')->flip() : collect();
        $boqIds = $user->hasPermission('boq.view')
            ? Boq::visibleTo($user)->whereIn('boqs.id', $raw->where('type', 'boq')->pluck('id'))->pluck('boqs.id')->flip() : collect();

        return $raw->filter(fn (array $item) => $item['type'] === 'project' ? $projectIds->has($item['id']) : $boqIds->has($item['id']))
            ->map(fn (array $item) => [
                'label' => $item['label'],
                'sublabel' => $item['sublabel'],
                'url' => $item['type'] === 'project' ? route('projects.show', $item['id']) : route('boqs.show', $item['id']),
                'icon' => $item['type'] === 'project' ? 'fa-folder-open' : 'fa-file-invoice-dollar',
            ])->values()->all();
    }

    /** Pages and actions the user can open, with extra words people search for. */
    private function pages(User $user): array
    {
        $page = fn (string $label, string $route, string $icon, bool $show = true, string $keywords = '', array $params = []) => $show && Route::has($route)
            ? ['label' => $label, 'sublabel' => null, 'url' => route($route, $params), 'icon' => $icon, 'keywords' => $keywords] : null;

        return array_values(array_filter([
            $page(__('New project'), 'projects.create', 'fa-folder-plus', $user->hasPermission('projects.create'), 'create add'),
            $page(__('New BOQ'), 'boqs.create', 'fa-file-circle-plus', true, 'create upload import add'),
            $page(__('Record an expense'), 'expenses.index', 'fa-receipt', true, 'spend receipt purchase add new', ['new' => 1]),
            $page(__('Add a material price'), 'hardware-prices.index', 'fa-tag', $user->hasPermission('hardware-prices.manage'), 'supplier quote create new', ['new' => 1]),
            $page(__('Prices from a quote photo'), 'hardware-prices.index', 'fa-camera', $user->hasPermission('hardware-prices.manage'), 'quotation camera scan supplier', ['quote' => 1]),
            $page(__('Dashboard'), 'dashboard', 'fa-chart-line', true, 'today home'),
            $page(__('Projects'), 'projects.index', 'fa-folder-open', $user->hasPermission('projects.view')),
            $page(__('BOQs'), 'boqs.index', 'fa-file-invoice-dollar', $user->hasPermission('boq.view'), 'bill of quantities'),
            $page(__('Expenses & Receipts'), 'expenses.index', 'fa-receipt', true, 'spend'),
            $page(__('Get Prices'), 'hardware-prices.index', 'fa-tags', $user->hasPermission('hardware-prices.view'), 'materials hardware search'),
            $page(__('Price Changes'), 'hardware-prices.changes', 'fa-arrow-trend-up', $user->hasPermission('hardware-prices.view')),
            $page(__('Compare Prices'), 'hardware-prices.compare', 'fa-scale-balanced', $user->hasPermission('hardware-prices.view')),
            $page(__('Follow-ups & Deadlines'), 'reports.actions', 'fa-list-check', $user->hasPermission('reports.view'), 'tasks actions'),
            $page(__('Project Summary'), 'reports.projects', 'fa-folder-tree', $user->hasPermission('reports.view'), 'report'),
            $page(__('Accounting'), 'reports.accounting', 'fa-chart-pie', $user->hasPermission('reports.view'), 'budget report spend'),
            $page(__('Adoption'), 'reports.adoption', 'fa-chart-simple', $user->hasPermission('reports.view'), 'usage report'),
            $page(__('Preferences'), 'preferences', 'fa-palette', true, 'settings theme menu'),
            $page(__('Notifications'), 'profile.edit', 'fa-bell', true, 'morning brief email sms whatsapp', ['tab' => 'notifications']),
        ]));
    }
}
