@extends('layout')
@section('title', $title)
@push('chart-scripts')
@if($type === 'expiry')<link rel="stylesheet" href="{{ asset('expiry-settings.css') }}">@endif
@if($type === 'activity')<link rel="stylesheet" href="{{ asset('activity.css') }}">@endif
@endpush
@section('content')
@include('partials.export-all-reports')

@php
    $printFilters = ['Search' => $filters['q'] ?? null];
    if ($filterDate) {
        $printFilters += ['From' => $filters['from'] ?? null, 'To' => $filters['to'] ?? null];
    }
    $statusLabels = $type === 'stock' ? ['low' => 'Low stock', 'on_order' => 'On order'] :
        ($type === 'expiry' ? ['near' => 'Near expiry', 'expired' => 'Expired', 'quarantined' => 'Quarantined'] : []);
    if ($type === 'activity') {
        $printFilters += ['Actor' => $activityActors->get($filters['actor'] ?? null),
            'Action' => filled($filters['action'] ?? null) ? \App\ActivityLog::actionLabel($filters['action']) : null];
    }
    $printFilters['Status'] = $statusLabels[$status] ?? null;
@endphp
@include('partials.document-print', ['landscape' => in_array($type, ['deliveries','activity'], true), 'printExpiryWindow'=>$type === 'expiry' ? $threshold : null])
@if($type === 'activity')
<header class="page-header activity-header">
    <div><h1>Activity log</h1><p>Who did what, and when. Times are in Manila time.</p></div>
    <div class="actions no-print">@include('partials.export-excel')<button type="button" class="secondary" data-print>Print current page</button></div>
</header>
@else
@include('partials.page', ['heading' => $title, 'subtitle' => $type === 'expiry' ? 'Expiry-tracked batches within the '.$threshold.'-day warning window.' : null, 'action' => $type === 'expiry' && auth()->user()->can('admin') ? ['/expiry/cleanup', 'Preview expired cleanup'] : null])
@endif
@if($type !== 'activity')<button type="button" class="secondary no-print" data-print>Print current page</button>@endif
@if($type === 'expiry')
    @php
        $canSaveThreshold = auth()->user()->can('admin');
    @endphp
    <section class="panel no-print expiry-setting">
        <form class="filter expiry-threshold-form" method="post" action="{{ url('/expiry/settings') }}">
            @csrf
            <label class="field" for="near-expiry-days">Near-expiry warning (days)
                <small id="near-expiry-help">Batches that expire within this many days are flagged as near expiry. Batches past their expiry date are always expired and blocked from issue, whatever this number is.</small>
                <span class="expiry-days-control"><input id="near-expiry-days" type="number" name="near_expiry_days"
                    value="{{ $canSaveThreshold ? old('near_expiry_days',$threshold) : $threshold }}" inputmode="numeric"
                    min="{{ \App\Inventory::NEAR_EXPIRY_MIN_DAYS }}" max="{{ \App\Inventory::NEAR_EXPIRY_MAX_DAYS }}"
                    aria-describedby="near-expiry-help{{ $errors->has('near_expiry_days') ? ' near-expiry-error' : '' }}"
                    @if($errors->has('near_expiry_days')) aria-invalid="true" @endif required @disabled(!$canSaveThreshold)><span>days</span></span>
            </label>
            @error('near_expiry_days')<small id="near-expiry-error" class="expiry-field-error">{{ $message }}</small>@enderror
            <div class="expiry-threshold-actions"><button class="secondary" @disabled(!$canSaveThreshold)>Save threshold</button></div>
            @unless($canSaveThreshold)<small class="expiry-admin-note">Only administrators can change this</small>@endunless
        </form>
        <div class="expiry-window-info muted">
        <p>Currently flags batches expiring on or before {{ $expiryWindow['cutoff'] }} ({{ $threshold }} days from today).</p>
        <p>@qty($expiryWindow['count']) batches are in this window now.</p>
        <small class="muted">Window count covers unexpired, expiry-tracked batches with stock on hand. Expired batches remain in the list. The expiry date itself counts as expired in Manila time.</small>
        </div>
    </section>
    <div class="expiry-state-legend" aria-label="Expiry states">
        <span><span class="tag bad">Expired</span> (on or past the expiry date)</span>
        <span><span class="tag warn">Near expiry</span> (within the window)</span>
        <span><span class="tag good">Safe</span> (beyond the window)</span>
    </div>
@endif
@if($type === 'activity')
<div class="activity-summary" aria-label="Activity log totals">
    <div><span>Matching records</span><strong>@qty($activitySummary->matching)</strong></div>
    <div><span>Events today</span><strong>@qty($activitySummary->today)</strong></div>
    <div><span>Sign-ins today</span><strong>@qty($activitySummary->signins)</strong></div>
    <div><span>Exports today</span><strong>@qty($activitySummary->exports)</strong></div>
</div>
@else
<div class="report-band">
    <div><strong>@qty($rows->total())</strong><span>{{ $type === 'expiry' ? 'Matching batches' : 'Matching records' }}</span></div>
    @if($type === 'stock')<div><strong>@money($total)</strong><span>Filtered inventory value</span></div>@endif
    @if($type === 'expiry')<div><strong>@qty($threshold) days</strong><span>Configured warning window</span></div>@endif
</div>
@endif
@if($movements)
    <section class="panel"><div class="section-title"><h2>Daily stock movements</h2><small>Last 7 days · Units</small></div>@include('partials.movements')</section>
    <div class="split">
        <section class="panel">@include('partials.category-value')</section>
        <section class="panel">@include('partials.expiry-risk')</section>
    </div>
@endif
<section class="panel {{ $type === 'stock' ? 'stock-ledger' : '' }}">
    @if($type === 'stock')<h2 class="print-only">Stock balances</h2>@endif
    @if($type === 'activity')
    @php
        $todayRange = now('Asia/Manila')->toDateString();
        $sevenFrom = now('Asia/Manila')->subDays(6)->toDateString();
        $thirtyFrom = now('Asia/Manila')->subDays(29)->toDateString();
        $rangeSelected = request('from') === $todayRange && request('to') === $todayRange ? 'today'
            : (request('from') === $sevenFrom && request('to') === $todayRange ? '7'
            : (request('from') === $thirtyFrom && request('to') === $todayRange ? '30' : null));
    @endphp
    <form method="get" class="filter activity-filter no-print" aria-label="Activity log filters">
        <small class="muted">Dates are shown as YYYY-MM-DD. Date fields use your browser’s format.</small>
        <div class="quick-ranges" aria-label="Quick date ranges">
            <a href="{{ url()->query('/reports/activity', array_merge($filters, ['from'=>$todayRange,'to'=>$todayRange])) }}" @if($rangeSelected === 'today') aria-current="true" @endif>Today</a>
            <a href="{{ url()->query('/reports/activity', array_merge($filters, ['from'=>$sevenFrom,'to'=>$todayRange])) }}" @if($rangeSelected === '7') aria-current="true" @endif>Last 7 days</a>
            <a href="{{ url()->query('/reports/activity', array_merge($filters, ['from'=>$thirtyFrom,'to'=>$todayRange])) }}" @if($rangeSelected === '30') aria-current="true" @endif>Last 30 days</a>
        </div>
        <label class="field search-field">Search<input type="search" name="q" aria-label="Search activity" value="{{ request('q') }}" maxlength="120" placeholder="Actor, record or details"></label>
        <label class="field">From<input type="date" name="from" value="{{ request('from') }}" max="{{ request('to') ?: '9999-12-31' }}" aria-label="From date"></label>
        <label class="field">To<input type="date" name="to" value="{{ request('to') }}" min="{{ request('from') ?: '' }}" aria-label="To date"></label>
        @can('admin')
        <label class="field">Actor<select name="actor" aria-label="Actor"><option value="">All actors</option>@foreach($activityActors as $id => $name)<option value="{{ $id }}" @selected((string) request('actor') === (string) $id)>{{ $name }}</option>@endforeach</select></label>
        @endcan
        <label class="field">Action<select name="action" aria-label="Action"><option value="">All actions</option>@foreach($activityActions as $action)<option value="{{ $action }}" @selected(request('action') === $action)>{{ \App\ActivityLog::actionLabel($action) }}</option>@endforeach</select></label>
        @if(request('per_page'))<input type="hidden" name="per_page" value="{{ request('per_page') }}">@endif
        <div class="actions"><button class="secondary" type="submit">Apply filters</button><a href="{{ url('/reports/activity') }}">Reset</a></div>
    </form>
    @else
    <form method="get" class="filter">
        <label class="field">Search<input name="q" value="{{ request('q') }}"></label>
        @if($filterDate)
            <label class="field">From<input type="date" name="from" value="{{ request('from') }}"></label>
            <label class="field">To<input type="date" name="to" value="{{ request('to') }}"></label>
        @endif
        @if(in_array($type, ['stock','expiry'], true))
            <label class="field">Filter<select name="status">
                @foreach(($type === 'stock' ? ['all'=>'All items','low'=>'Low stock','on_order'=>'On order'] : ['all'=>'All expiry alerts','near'=>'Near expiry','expired'=>'Expired','quarantined'=>'Quarantined']) as $key => $label)
                    <option value="{{ $key }}" @selected($status === $key)>{{ $label }}</option>
                @endforeach
            </select></label>
        @endif
        <div class="actions"><button class="secondary">Apply filters</button><a href="{{ url('/reports/'.$type) }}">Reset</a>
            @if($type !== 'suppliers')@include('partials.export-excel')@endif
        </div>
    </form>
    @endif
    @if($total !== null)<p><strong>Filtered inventory value</strong> @money($total) <small>· PHP · On-hand units valued at moving average cost</small></p>@endif
    @if($type === 'activity')<div class="activity-table-wrap" tabindex="0" role="region" aria-label="Activity log records"><table class="activity-table">@else<div class="table-wrap"><table>@endif
    @switch($type)
    @case('stock')
        <thead><tr><th>Item</th><th>Category</th><th class="num">Available</th><th class="num">On hand</th><th class="num">On order</th><th class="num">Reorder level</th><th class="num">Avg. cost</th><th class="num">Value</th></tr></thead><tbody>
        @forelse($rows as $row)
            <tr><td>{{ $row->name }}<small>{{ $row->code }} · {{ $row->unit }}{{ $row->active ? '' : ' · Inactive' }}</small></td><td>{{ $row->category }}</td><td class="num">@qty($row->available)@if($row->active)<small class="print-only stock-label">{{ $row->available <= 0 ? 'Out of stock' : ($row->available < $row->reorder_level ? 'Low stock' : 'In stock') }}</small>@endif</td><td class="num">@qty($row->on_hand)</td><td class="num">@qty($row->on_order)</td><td class="num">@qty($row->reorder_level)</td><td class="num">@money($row->average_cost)</td><td class="num">@money($row->value)</td></tr>
        @empty<tr><td colspan="8" class="empty">No matching stock records.</td></tr>@endforelse
        @break
    @case('expiry')
        <thead><tr><th>Item</th><th>Internal Batch ID</th><th>Manufacturer lot</th><th>Expiry</th><th class="num">Remaining</th><th>Status</th></tr></thead><tbody>
        @forelse($rows as $row)
            @php $expired = $row->expiry_date <= \App\Inventory::today(); @endphp
            <tr><td>{{ $row->name }}<small>{{ $row->code }}</small></td><td>{{ \App\Inventory::batchReference($row->id) }}</td><td>{{ $row->lot ?? 'Not specified' }}</td><td>{{ $row->expiry_date }}</td><td class="num">@qty($row->remaining)</td><td><span class="tag {{ $expired ? 'bad' : 'warn' }}">{{ $row->quarantined ? 'Quarantined' : ($expired ? 'Expired' : 'Near expiry') }}</span></td></tr>
        @empty<tr><td colspan="6" class="empty">No matching expiry alerts.</td></tr>@endforelse
        @break
    @case('suppliers')
        <thead><tr><th>Supplier</th><th>Contact</th><th>Address</th><th>Delivery schedule</th><th>Status</th></tr></thead><tbody>
        @forelse($rows as $row)
            <tr><td><strong>{{ $row->name }}</strong></td><td>{{ $row->contact_person ?: '-' }}<small>{{ $row->phone }} {{ $row->email }}</small></td><td>{{ $row->address ?: '-' }}</td><td>{{ blank($row->delivery_schedule) ? 'Not specified' : $row->delivery_schedule }}</td><td>{{ $row->active ? 'Active' : 'Inactive' }}</td></tr>
        @empty<tr><td colspan="5" class="empty">No matching suppliers.</td></tr>@endforelse
        @break
    @case('deliveries')
        <thead><tr><th>Receipt</th><th>Date</th><th>Supplier</th><th>Purchase order</th></tr></thead><tbody>
        @forelse($rows as $row)
            <tr><td><a class="mono" href="{{ url('/transactions/'.$row->id) }}">{{ $row->reference }}</a></td><td>{{ $row->posted_on }}</td><td>{{ $row->supplier }}</td><td class="mono">{{ $row->order_reference ?? '—' }}</td></tr>
        @empty<tr><td colspan="4" class="empty">No matching deliveries.</td></tr>@endforelse
        @break
    @case('activity')
        <thead><tr><th scope="col">Time (Manila)</th><th scope="col">Actor</th><th scope="col">Action</th><th scope="col">Record</th><th scope="col">Details</th></tr></thead><tbody>
        @forelse($rows as $row)
            @php
                $actionClass = str_starts_with($row->action, 'stock') ? 'stock'
                    : ($row->action === 'login' ? 'login'
                    : ($row->action === 'excel_export' ? 'excel'
                    : (in_array($row->action, ['account_deactivated','permission_grant_revoked','restored'], true) ? 'danger' : '')));
                $time = \Carbon\Carbon::parse($row->created_at, 'UTC')->timezone('Asia/Manila');
            @endphp
            <tr>
                <td class="activity-time"><time datetime="{{ $time->toIso8601String() }}">{{ $time->format('Y-m-d H:i') }}</time></td>
                <td>{{ $row->actor ?? 'System' }}</td>
                <td><span class="activity-action {{ $actionClass }}" aria-label="Action: {{ \App\ActivityLog::actionLabel($row->action) }}">{{ \App\ActivityLog::actionLabel($row->action) }}</span></td>
                <td class="activity-record">@if($row->record_url)<a href="{{ $row->record_url }}">{{ $row->record_label }}</a>@else{{ $row->record_label }}@endif</td>
                <td class="activity-details"><span class="activity-detail-preview">{{ $row->detail_summary }}</span>@if($row->detail_long)<details><summary>Show more</summary><span>{{ $row->detail_long }}</span></details>@endif</td>
            </tr>
        @empty
            <tr><td colspan="5" class="activity-empty">No matching records<div class="actions"><a class="button secondary" href="{{ url('/reports/activity') }}">Reset</a></div></td></tr>
        @endforelse
        @break
    @default
    @endswitch
    </tbody></table></div>
    @include('partials.pages')
</section>

@endsection
