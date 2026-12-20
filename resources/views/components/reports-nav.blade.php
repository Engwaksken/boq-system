{{-- Tabs shared by the report pages. --}}
<nav class="boq-segmented" aria-label="{{ __('Reports') }}">
    <a href="{{ route('reports.accounting') }}" @class(['is-active' => request()->routeIs('reports.accounting')]) @if(request()->routeIs('reports.accounting')) aria-current="page" @endif>{{ __('Accounting') }}</a>
    @if(auth()->user()->hasPermission('projects.view'))
        <a href="{{ route('reports.projects') }}" @class(['is-active' => request()->routeIs('reports.projects')]) @if(request()->routeIs('reports.projects')) aria-current="page" @endif>{{ __('Project summary') }}</a>
        <a href="{{ route('reports.actions') }}" @class(['is-active' => request()->routeIs('reports.actions')]) @if(request()->routeIs('reports.actions')) aria-current="page" @endif>{{ __('Actions & deadlines') }}</a>
    @endif
    @if(auth()->user()->isSuperAdmin() || auth()->user()->hasAnyRole(['administrator', 'admin']))
        <a href="{{ route('reports.adoption') }}" @class(['is-active' => request()->routeIs('reports.adoption')]) @if(request()->routeIs('reports.adoption')) aria-current="page" @endif>{{ __('Adoption') }}</a>
    @endif
</nav>
