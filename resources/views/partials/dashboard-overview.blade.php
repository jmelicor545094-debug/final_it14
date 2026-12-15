@push('chart-scripts')
<link rel="stylesheet" href="{{ asset('dashboard.css') }}">


@endpush
@php
    $money = fn ($amount) => \App\NumberFormat::money($amount);
    $above = $items ? round(100 * $coverage->sum('above') / $items) : 0;
    $targets = $coverage->sum('target');
    $percent = $targets ? round(100 * $coverage->sum('units') / $targets) : null;
    $unitTotal = array_sum(array_column($riskUnits, 'count'));
    $parts = collect($categoryValues)->map(fn ($c) => $c + ['percent' => $value > 0 ? round(100 * $c['value'] / $value, 1) : 0]);
    $payload = compact('history','annualOrders','riskUnits','year','currentYear','monthlyTotals') + ['months'=>$displayMonths] + ['categories'=>$parts->values(), 'coverage'=>$coverage->whereNotNull('percent')->values(), 'month'=>now('Asia/Manila')->month];
@endphp
<div class="overview-title"><h1>Dashboard</h1><span>Current stock · {{ now('Asia/Manila')->format('d M Y') }}</span></div>
<div class="overview" data-dashboard="{{ json_encode($payload, JSON_THROW_ON_ERROR) }}">
    <section class="board balance dark-card">
        <div class="board-head"><h2>Inventory value</h2><a href="{{ url('/reports/stock') }}">Stock summary</a></div>
        <strong class="big">{{ $money($value) }}</strong><small>On hand · including quarantine</small>
        <div class="ring-row"><span class="stock-ring" style="--progress:{{ $above }}%"><b>{{ $above }}%</b></span><span>Active items above reorder level</span></div>
        @include('partials.dashboard-plot',['id'=>'history','label'=>'Inventory value over the last 30 days','data'=>$history])
        <small>{{ $change === null ? 'Historical value unavailable' : 'Change vs. last week · '.($change > 0 ? '+' : '').$money($change) }}</small>
        @if($history)<details><summary>30-day values</summary>@foreach($history as $day)<div class="legend-row"><span>{{ $day['label'] }}</span><span>{{ $money($day['value']) }}</span></div>@endforeach</details>@endif
    </section>
    <section class="board movement">
        <div class="board-head"><h2>Stock movements</h2><strong data-month-total>{{ $monthlyTotals['in'] }}</strong></div>
        <div class="switches" role="group" aria-label="Monthly movement series">@foreach(['in'=>'Stock-in','out'=>'Stock-out','net'=>'Net'] as $k=>$v)<button type="button" data-month-mode="{{ $k }}" aria-pressed="{{ $k==='in'?'true':'false' }}">{{ $v }}</button>@endforeach</div>
        @include('partials.dashboard-plot',['id'=>'monthly','label'=>"Monthly stock movements in units for $year",'data'=>array_sum(array_column($displayMonths,'in')) + array_sum(array_column($displayMonths,'out'))])
        <small>Posted units - {{ $year }}</small>
        <p class="monthly-summary">Posted stock-in, stock-out and net units for {{ $year }}. {{ $monthlyTotals['in'] }}.</p>
        <form method="get" action="{{ url('/') }}" class="no-print month-range">
            <input type="hidden" name="year" value="{{ $year }}">
            <button type="submit" class="secondary" name="all_months" value="{{ $allMonths === '1' ? '0' : '1' }}"
                aria-expanded="{{ $allMonths === '1' ? 'true' : 'false' }}" aria-controls="monthly-movements-table">
                {{ $allMonths === '1' ? 'Show default months' : 'Show all 12 months' }}
            </button>
        </form>
        @include('partials.monthly-table')
    </section>
    <section class="board health"><h2>Stock health</h2><small>On hand as a percentage of reorder target</small>
        @include('partials.dashboard-plot',['id'=>'health','label'=>'Stock coverage by category','data'=>$coverage->whereNotNull('percent')->count()])
        <details><summary>Category coverage</summary>@foreach($coverage as $c)<div class="legend-row"><span>{{ $c->label }}</span><b>{{ $c->percent === null ? 'No target' : $c->percent.'%' }}</b></div>@endforeach</details>
    </section>
    <section class="board goals"><div class="board-head"><h2>Reorder coverage</h2><b>{{ $percent === null ? 'No target' : $percent.'%' }}</b></div>
        <small>@qty($coverage->sum('units')) on hand / @qty($targets) target</small>
        <progress aria-label="Overall reorder coverage" max="100" value="{{ min(100,$percent ?? 0) }}"></progress>
        @forelse($coverage->take(4) as $c)
            <div class="goal-row"><div class="legend-row"><b>{{ $c->label }}</b><span>{{ $c->percent === null ? 'No target' : $c->percent.'%' }}</span></div>
            <small>@qty($c->units) / @qty($c->target) units</small>
            @if($c->percent !== null)<progress aria-label="{{ $c->label }} coverage" max="100" value="{{ min(100,$c->percent) }}"></progress>@endif</div>
        @empty<p>No data yet.</p>@endforelse
    </section>
    <section class="board categories"><h2>Inventory value by category</h2>
        <div class="value-layout"><div class="donut">@include('partials.dashboard-plot',['id'=>'category','label'=>'On-hand inventory value by category','data'=>$value>0])@if($value>0)<b>{{ $money($value) }}</b>@endif</div>
        <div><div class="switches vertical" role="group" aria-label="Category legend units"><button type="button" data-unit="money" aria-pressed="true" aria-label="Show category values in pesos">₱</button><button type="button" data-unit="share" aria-pressed="false" aria-label="Show category percentages">%</button></div>
        @foreach($parts->take(2) as $c)<small>{{ $c['label'] }} · {{ $c['percent'] }}%</small><progress aria-label="{{ $c['label'] }} value share" max="100" value="{{ $c['percent'] }}"></progress>@endforeach</div></div>
        @foreach($parts->take(4) as $c)<div class="legend-row"><i class="dot tone-{{ $loop->index }}"></i><span>{{ $c['label'] }}</span><strong data-money="{{ $c['formatted'] }}" data-share="{{ $c['percent'] }}%">{{ $c['formatted'] }}</strong></div>@endforeach
        <a class="balance-chip" href="{{ url('/catalog/items') }}">@qty($items) active items</a>
    </section>
    <section class="board expiry"><div class="board-head"><h2>Expiry risk</h2><a href="{{ url('/reports/expiry') }}">Watch</a></div><small>Tracked units · {{ $threshold }}-day warning</small>
        <div class="donut">@include('partials.dashboard-plot',['id'=>'expiry','label'=>'Expiry risk by remaining units','data'=>$unitTotal])@if($unitTotal)<b>@qty($unitTotal)<small>units</small></b>@endif</div>
        @foreach($riskUnits as $bucket)<div class="legend-row"><i class="dot risk-{{ $loop->index }}"></i><span>{{ $bucket['label'] }}</span><small>{{ $unitTotal ? round(100*$bucket['count']/$unitTotal,1) : 0 }}%</small><strong>@qty($bucket['count'])</strong></div>@endforeach
    </section>
    @if($orders !== null)<section class="board purchases dark-card"><h2>Purchase orders</h2><small>Ordered / received · by year created</small>
        @include('partials.dashboard-plot',['id'=>'purchases','label'=>'Ordered and received purchase-order units','data'=>array_sum(array_column($annualOrders,'ordered'))])
        @foreach($annualOrders as $row)<div class="legend-row"><span>{{ $row['label'] }}</span><strong>@qty($row['ordered']) / @qty($row['received'])</strong></div>@endforeach
    </section>@endif
</div>
