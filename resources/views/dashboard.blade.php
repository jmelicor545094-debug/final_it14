@extends('layout')
@section('title', 'Dashboard')
@section('content')
@include('partials.document-print', ['printFilters'=>['Year'=>$year, 'Months'=>$allMonths === '1' ? 'All 12' : 'Default range']])
@include('partials.dashboard-overview')
<details class="dashboard-records"><summary>Stock details and recent activity</summary>
<div class="actions no-print"><a class="button primary" href="{{ url('/stock/in') }}">Receive stock</a><a class="button secondary" href="{{ url('/stock/out') }}">Issue stock</a></div>
<div class="split">
    <section class="panel">
        <div class="section-title"><h2>Stock movements</h2><small>Last 7 days · Units</small></div>
        @include('partials.movements')
    </section>
    <section class="panel">
        @include('partials.category-value')
        <h3>Active items by category</h3>
        @forelse($categories as $category)
            <div class="category-meter"><div><span>{{ $category->name }}</span><strong>@qty($category->total)</strong></div><meter min="0" max="{{ max(1, $items) }}" value="{{ $category->total }}" aria-label="{{ $category->name }}"></meter></div>
        @empty<p class="empty">No active categories with items.</p>@endforelse
    </section>
</div>
<div class="split">
    <section class="panel">
        @include('partials.expiry-risk')
    </section>
    <section class="panel">
        <div class="section-title"><h2>Recent transactions</h2><a href="{{ url('/transactions/history') }}">View history</a></div>
        <div class="table-wrap"><table><thead><tr><th>Movement</th><th>Recorded by</th><th>Date</th></tr></thead><tbody>
        @forelse($recent as $movement)
            <tr><td><a href="{{ url('/transactions/'.$movement->id) }}">{{ ['in'=>'Stock-in','out'=>'Stock-out','adjustment'=>'Adjustment','reversal'=>'Reversal'][$movement->type] }}</a></td><td>{{ $movement->actor }}</td><td class="nowrap">{{ $movement->posted_on }}</td></tr>
        @empty<tr><td colspan="3" class="empty">No movements posted yet.</td></tr>@endforelse
        </tbody></table></div>
    </section>
</div>
<div class="split">
    <section class="panel">
        <div class="section-title"><h2>Reorder watch</h2><a href="{{ url('/catalog/items?low=1') }}">View low stock</a></div>
        <ul class="list">
            @forelse($lowItems as $item)<li><span>{{ $item->name }} <small>{{ $item->code }}</small></span><span class="tag warn">@qty($item->available) / @qty($item->reorder_level)</span></li>
            @empty<li class="empty">No items below their reorder level.</li>@endforelse
        </ul>
    </section>
</div>
<div class="split">
    <section class="panel"><h2>Recently added items</h2><ul class="list">
        @forelse($recentItems as $item)<li><span>{{ $item->name }}</span><small>{{ $item->code }}</small></li>@empty<li class="empty">No items yet.</li>@endforelse
    </ul></section>
    <section class="panel"><h2>Pending work</h2><ul class="list">
        @if($orders !== null)<li><a href="{{ url('/orders') }}">Open purchase orders</a><strong>@qty($orders)</strong></li>@endif
        <li><a href="{{ url('/permissions') }}">Permission requests</a><strong>@qty($requests)</strong></li>
    </ul></section>
</div>
</details>
@endsection
