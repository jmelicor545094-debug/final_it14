@extends('layout')
@section('title', $adjustmentHistory ? 'Stock Adjustment History' : 'Transactions')
@section('content')
@php
    $path = $adjustmentHistory ? '/transactions/adjustment-history' : '/transactions/history';
    $views = ['active' => 'Active', 'archived' => 'Archived', 'all' => 'All'];
    $types = ['in' => 'Stock-in', 'out' => 'Stock-out', 'adjustment' => 'Adjustment', 'reversal' => 'Reversal'];
    $filterTypes = $adjustmentHistory ? ['adjustment' => 'Adjustment', 'reversal' => 'Reversal'] : $types;
@endphp
@include('partials.document-print', ['landscape' => true, 'printDetailsLegend'=>\App\TransactionParty::legend(), 'printFilters' => [
    'View' => $views[$mode], 'Search' => $filters['q'] ?? null, 'From' => $filters['from'] ?? null, 'To' => $filters['to'] ?? null,
    'Type' => $types[$filters['type'] ?? ''] ?? null, 'Item' => $items->get($filters['item'] ?? null),
    'Supplier (stock-in)' => $suppliers->get($filters['supplier'] ?? null), 'Recorded by' => $actors->get($filters['actor'] ?? null),
]])
@include('partials.page', [
    'heading' => $adjustmentHistory ? 'Stock Adjustment History' : 'Transactions',
    'subtitle' => $adjustmentHistory ? 'Review stock adjustments and their reversals.' : 'Search posted stock movements and open printable records.',
])
<button class="secondary no-print" type="button" data-print>Print current page</button>
@include('partials.record-views')
<section class="panel">
    <form class="filter" method="get">
        <input type="hidden" name="view" value="{{ $mode }}">
        <label class="field">Search<input name="q" value="{{ request('q') }}" placeholder="Reference, name or reason"></label>
        <label class="field">From<input type="date" name="from" value="{{ request('from') }}"></label>
        <label class="field">To<input type="date" name="to" value="{{ request('to') }}"></label>
        <label class="field">Type<select name="type"><option value="">All types</option>@foreach($filterTypes as $key => $label)@if($key !== 'adjustment' || $canViewAdjustments)<option value="{{ $key }}" @selected(request('type') === $key)>{{ $label }}</option>@endif @endforeach</select></label>
        @foreach(['item'=>['Item',$items],'supplier'=>['Supplier (stock-in)',$suppliers],'actor'=>['Recorded by',$actors]] as $key => [$label,$options])
            @if($key !== 'supplier' || !$adjustmentHistory)
            <label class="field">{{ $label }}<select name="{{ $key }}"><option value="">All</option>@foreach($options as $id => $name)<option value="{{ $id }}" @selected(request($key) == $id)>{{ $name }}</option>@endforeach</select></label>
            @elseif(request()->filled('supplier'))
                <input type="hidden" name="supplier" value="{{ request('supplier') }}">
                <small class="muted">Supplier (stock-in) filter is active. Reset filters to show adjustments.</small>
            @endif
        @endforeach
        <div class="actions"><button class="secondary">Apply filters</button><a href="{{ url($path.'?view='.$mode) }}">Reset</a>
            @include('partials.export-excel')
        </div>
    </form>
    <div class="table-wrap"><table><thead><tr><th>Reference</th><th>Type</th><th>Date</th>@if($adjustmentHistory)<th class="num">Quantity change</th>@endif<th>Details</th><th>Recorded by</th><th>Status</th></tr></thead><tbody>
    @forelse($rows as $row)
        <tr>
            <td><a class="mono" href="{{ url('/transactions/'.$row->id) }}" title="{{ $row->reference }}" aria-label="{{ $row->reference }}"><span class="reference-screen">{{ \App\AdjustmentReference::display($row->reference) }}</span><span class="reference-print">{{ $row->reference }}</span></a></td>
            <td>{{ $adjustmentHistory ? \App\AdjustmentReference::type($row) : $types[$row->type] }}</td>
            <td class="nowrap">{{ $row->posted_on }}</td>
            @if($adjustmentHistory)
                <td class="num">{{ $row->quantity_change > 0 ? '+' : '' }}@qty($row->quantity_change)</td>
            @endif
            <td class="transaction-party adjustment-reason">@include('partials.transaction-party', ['partyRecord'=>$row])</td>
            <td>{{ $row->actor }}</td>
            <td><span class="tag {{ $row->archived_at ? '' : 'good' }}">{{ $row->archived_at ? 'Archived' : 'Posted' }}</span></td>
        </tr>
    @empty<tr><td colspan="{{ $adjustmentHistory ? 7 : 6 }}" class="empty">{{ $adjustmentHistory ? 'No matching stock adjustments.' : 'No matching transactions.' }}</td></tr>@endforelse
    </tbody></table></div>
    @include('partials.pages')
</section>

@endsection

@pushOnce('chart-scripts','adjustment-history-style')
<style>
.reference-print { display:none; }
.adjustment-views { display:flex; flex-wrap:wrap; gap:.5rem; margin:1rem 0; }
.adjustment-views a { display:inline-flex; align-items:center; gap:.5rem; min-height:36px; padding:.4rem .8rem; border:1px solid var(--line); border-radius:6px; color:var(--ink); text-decoration:none; }
.adjustment-views a[aria-current] { background:var(--surface); color:var(--teal); border-color:currentColor; font-weight:700; }
.adjustment-views a:focus-visible { outline:3px solid var(--teal); outline-offset:2px; }
.adjustment-reason { min-width:16rem; max-width:32rem; overflow-wrap:anywhere; }
.adjustment-reason summary { cursor:pointer; text-decoration:underline; }
@media print {
    .reference-screen { display:none !important; }
    .reference-print { display:inline !important; overflow-wrap:anywhere; }
    .adjustment-views { display:none !important; }
    .adjustment-reason details > p { display:block !important; }
    .adjustment-reason details { content-visibility:visible !important; }
    .adjustment-reason:has(details) .reason-preview, .adjustment-reason summary { display:none !important; }
}
</style>
@endPushOnce
