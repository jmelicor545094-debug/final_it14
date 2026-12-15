<div class="section-title"><h2>Expiry risk</h2><a href="{{ url('/reports/expiry') }}">Expiry watch</a></div>
@include('partials.inventory-chart', [
    'chartId' => 'expiry-risk',
    'label' => 'Expiry risk by number of batches with stock on hand',
    'kind' => 'expiry-risk',
    'series' => $expiryRisk,
    'summary' => 'Expiry-tracked batches with stock on hand. Warning window: '.$threshold.' days. Safe starts after '.max(30, $threshold).' days.',
    'hasData' => array_sum(array_column($expiryRisk, 'count')) > 0,
])
<div class="table-wrap chart-table">
    <table aria-label="Expiry risk by batch count">
        <thead><tr><th scope="col">Expiry risk</th><th scope="col" class="num">Batches</th></tr></thead>
        <tbody>
            @foreach($expiryRisk as $bucket)
                <tr><th scope="row">{{ $bucket['label'] }}</th><td class="num">@qty($bucket['count'])</td></tr>
            @endforeach
        </tbody>
    </table>
</div>
