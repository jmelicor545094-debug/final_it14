<p class="muted chart-summary" id="{{ $chartId }}-summary">{{ $summary }}</p>
@if($hasData)
    <div class="inventory-chart" data-inventory-chart="{{ $kind }}" data-series="{{ json_encode($series, JSON_THROW_ON_ERROR) }}">
        <div class="chart-frame" data-chart-frame role="img" aria-label="{{ $label }}" aria-describedby="{{ $chartId }}-summary"></div>
        <ul class="plot-legend" aria-label="Chart legend">
            @if($kind === 'movements')
                <li><i style="--swatch:var(--aqua)"></i>Stock-in</li><li><i style="--swatch:var(--slate)"></i>Stock-out</li>
            @else
                @php($colors = $kind === 'category-value' ? ['aqua','blue','slate','amber','green','muted'] : ['red','amber','blue','green'])
                @foreach($series as $row)
                    <li><i style="--swatch:var(--{{ $colors[$loop->index % count($colors)] }})"></i>{{ $row['label'] }} · {{ $row['formatted'] ?? \App\NumberFormat::qty($row['count']) }}</li>
                @endforeach
            @endif
        </ul>
    </div>
@else
    <p class="empty">No data yet.</p>
@endif
