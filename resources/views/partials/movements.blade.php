@php
    $receivedTotal = array_sum(array_column($movements, 'received'));
    $issuedTotal = array_sum(array_column($movements, 'issued'));
@endphp
@include('partials.inventory-chart', [
    'chartId' => 'stock-movements',
    'label' => 'Daily stock-in and stock-out grouped bar chart',
    'kind' => 'movements',
    'series' => $movements,
    'summary' => \App\NumberFormat::qty($receivedTotal).' units received and '.\App\NumberFormat::qty($issuedTotal).' units issued over the last seven days.',
    'hasData' => $receivedTotal > 0 || $issuedTotal > 0,
])
<div class="table-wrap chart-table">
    <table aria-label="Daily stock movements in units">
        <thead><tr><th scope="col">Date</th><th scope="col" class="num">Stock-in</th><th scope="col" class="num">Stock-out</th></tr></thead>
        <tbody>
            @foreach($movements as $day)
                <tr><th scope="row">{{ $day['date'] }}</th><td class="num">@qty($day['received'])</td><td class="num">@qty($day['issued'])</td></tr>
            @endforeach
        </tbody>
        <tfoot class="print-only print-total"><tr><th scope="row">Total units</th><td class="num">@qty($receivedTotal)</td><td class="num">@qty($issuedTotal)</td></tr></tfoot>
    </table>
</div>
