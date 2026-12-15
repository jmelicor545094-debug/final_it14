@php($categoryTotal = collect($categoryValues)->reduce(fn ($sum, $entry) => bcadd($sum, $entry['value'], 6), '0'))
<div class="section-title"><h2>Inventory value by category</h2><small>PHP</small></div>
@include('partials.inventory-chart', [
    'chartId' => 'category-value',
    'label' => 'Inventory value by category in Philippine pesos',
    'kind' => 'category-value',
    'series' => $categoryValues,
    'summary' => 'On-hand value at moving weighted-average cost, including quarantined units.',
    'hasData' => collect($categoryValues)->contains(fn ($category) => bccomp($category['value'], '0', 6) > 0),
])
<div class="table-wrap chart-table">
    <table aria-label="Inventory value by category in Philippine pesos">
        <thead><tr><th scope="col">Category</th><th scope="col" class="num">Value (PHP)</th></tr></thead>
        <tbody>
            @forelse($categoryValues as $category)
                <tr><th scope="row">{{ $category['label'] }}</th><td class="num">@money($category['value'])</td></tr>
            @empty<tr><td colspan="2" class="empty">No stock on hand.</td></tr>@endforelse
        </tbody>
        <tfoot class="print-only print-total"><tr><th scope="row">Total inventory value</th><td class="num">@money(bcadd($categoryTotal, '0.005', 2))</td></tr></tfoot>
    </table>
</div>
