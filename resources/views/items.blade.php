@extends('layout')
@section('title', 'Inventory')
@push('chart-scripts')
<link rel="stylesheet" href="{{ asset('items.css') }}">
@endpush
@section('content')
@php
    $money = fn ($value) => \App\ExcelExport::money($value);
    $activeStock = request()->boolean('low') ? 'low' : (request('stock') ?: 'all');
@endphp
@include('partials.document-print', ['landscape' => true, 'printFilters' => $filters])
<div class="item-catalog">
<header class="page-header">
    <div><h1>Inventory</h1><p>Review item balances, issue order and inventory cost.</p></div>
    <div class="actions no-print">@include('partials.export-excel')
        @can('admin')<a class="button primary" href="{{ url('/catalog/items/edit') }}">Add item</a>@endcan
    </div>
</header>

<div class="item-summary" aria-label="Whole catalog totals">
    @foreach(['all'=>['Total items',$summary->total,[]], 'low'=>['Low stock',$summary->low,['low'=>1]], 'out'=>['Out of stock',$summary->empty_count,['stock'=>'out']]] as $key => [$label,$count,$params])
        <a href="{{ url()->query('/catalog/items', $params) }}" @if($activeStock === $key) aria-current="true" @endif><span>{{ $label }}</span><strong>@qty($count)</strong></a>
    @endforeach
    <div><span>Inventory value (PHP)</span><strong>@money($summary->value)</strong></div>
</div>
<section class="panel">
    <form class="filter no-print item-filters" method="get" data-inline-search aria-label="Inventory filters">
        <label class="field">Search<input name="q" aria-label="Search item name or SKU" value="{{ request('q') }}" placeholder="Item name or SKU"></label>
        @foreach(['category'=>['Category',$categories], 'supplier'=>['Supplier',$suppliers], 'status'=>['Status',[1=>'Active',0=>'Inactive']], 'issue'=>['Issue order',['FEFO'=>'FEFO','FIFO'=>'FIFO']]] as $key => [$label,$options])
            <label class="field">{{ $label }}<select name="{{ $key }}" aria-label="{{ $label }}"><option value="">All</option>
                @foreach($options as $id => $name)<option value="{{ $id }}" @selected((string) request($key) === (string) $id)>{{ $name }}</option>@endforeach
            </select></label>
        @endforeach
        <div class="item-filter-actions">
            @if(request('stock') === 'out')<label class="low-stock-filter"><input type="checkbox" name="stock" value="out" checked aria-label="Out of stock only"><span>Out of stock only</span></label>@endif
            <label class="low-stock-filter"><input id="low-stock-only" type="checkbox" name="low" value="1" @checked(request()->boolean('low')) aria-label="Low stock only"><span>Low stock only</span></label>
            <div class="actions"><button class="secondary" type="submit">Apply filters</button><a href="{{ url('/catalog/items') }}" aria-label="Reset inventory filters">Reset</a></div>
        </div>
        <input type="hidden" name="sort" value="{{ $sort }}"><input type="hidden" name="direction" value="{{ $direction }}">
    </form>
    <p class="muted">FEFO = First Expired, First Out. FIFO = First In, First Out.</p>
    <div class="table-wrap item-scroll" tabindex="0" role="region" aria-label="Inventory items table">
    <table><thead><tr>
        @foreach(['Item'=>'name','Category'=>'category','Issue order'=>null,'Available'=>'available','On hand'=>null,'On order'=>null,'Avg. cost'=>null,'Value (PHP)'=>'value'] as $label => $key)
            <th scope="col" @class(['num'=>$loop->index >= 3]) @if($key) aria-sort="{{ $sort === $key ? ($direction === 'asc' ? 'ascending' : 'descending') : 'none' }}" @endif>
                @if($key)<a href="{{ url()->query('/catalog/items', array_merge($filters,['sort'=>$key,'direction'=>$sort === $key && $direction === 'asc' ? 'desc' : 'asc'])) }}">{{ $label }} <span aria-hidden="true">{{ $sort !== $key ? '↕' : ($direction === 'asc' ? '↑' : '↓') }}</span></a>@else{{ $label }}@endif
            </th>
        @endforeach
        <th class="no-print">Actions</th>
    </tr></thead><tbody>
        @forelse($rows as $row)
            @php
                $state = $row->available == 0 ? 'out' : ($row->available <= $row->reorder_level ? 'low' : 'in');
                $batch = $batches->get($row->id);
            @endphp
            <tr class="stock-{{ $state }}">
                <td><strong class="item-name">{{ $row->name }}</strong><small class="item-meta @if(strlen((string) $row->code) > 24) long-sku @endif">{{ $row->code }} · {{ $row->unit }}</small>
                    @if(!$row->active)<span class="tag">Inactive</span>@endif
                </td>
                <td>{{ $row->category }}</td>
                <td><span class="tag {{ $row->expiry_tracked ? 'issue-fefo' : 'issue-fifo' }}" title="{{ $row->expiry_tracked ? 'Expiry-tracked / FEFO' : 'Non-expiring / FIFO' }}">{{ $row->expiry_tracked ? 'FEFO' : 'FIFO' }}</span>
                    <small class="issue-detail">@if(!$row->on_hand)No stock on hand
                        @elseif(!$row->available)No stock available for issue
                        @elseif($row->expiry_tracked)Next expiry {{ $batch?->next_expiry ?? '—' }}@else Oldest received {{ $batch?->oldest ?? '—' }}@endif</small>
                    @foreach(['expired'=>'Expired','near_expiry'=>'Near expiry','quarantined'=>'Quarantined'] as $flag => $label)
                        @if(($row->expiry_tracked || $flag === 'quarantined') && ($batch?->$flag ?? 0) > 0)<small class="issue-detail">{{ $label }}: {{ $batch->$flag }} {{ $batch->$flag == 1 ? 'unit' : 'units' }}</small>@endif
                    @endforeach
                </td>
                <td class="num stock-balance"><strong>@qty($row->available)</strong><small>/ reorder @qty($row->reorder_level)</small>
                    <span class="tag {{ ['in'=>'good','low'=>'warn','out'=>'bad'][$state] }}">{{ ['in'=>'In stock','low'=>'Low stock','out'=>'Out of stock'][$state] }}</span>
                </td>
                <td class="num">@qty($row->on_hand)</td><td class="num">@if($row->on_order)@qty($row->on_order)@else<span class="muted" aria-label="0">—</span>@endif</td>
                <td class="num">@money($row->average_cost)</td><td class="num">@money($row->value)</td>
                <td class="no-print"><div class="item-actions">
                    @can('admin')<a href="{{ url('/catalog/items/edit/'.$row->id) }}" aria-label="Edit {{ $row->name }}" title="Edit {{ $row->name }}">✎</a>@endcan
                    @if($row->active)<a href="{{ url()->query('/stock/in',['item_id'=>$row->id]) }}" aria-label="Stock in {{ $row->name }}" title="Stock in {{ $row->name }}">＋</a>@endif
                </div></td>
            </tr>
        @empty<tr><td colspan="9" class="empty">No matching records.</td></tr>@endforelse
    </tbody></table></div>
    <footer class="item-footer"><span>Showing @qty($rows->firstItem() ?? 0) to @qty($rows->lastItem() ?? 0) of @qty($rows->total()) items</span>
        <strong>Page total: PHP @money($pageTotal)</strong>
        @include('partials.pages', ['hideCount'=>true])
    </footer>
</section>
</div>
@endsection
