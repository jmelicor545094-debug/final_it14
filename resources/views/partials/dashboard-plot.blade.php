@if($data)
    <div class="board-plot" data-plot="{{ $id }}" role="img" aria-label="{{ $label }}"></div>
    @if($id !== 'monthly')
    @php
        [$columns,$records] = match ($id) {
            'history' => [['Date','Value (PHP)'], collect($history)->map(fn ($r) => [$r['label'],$money($r['value'])])],
            'health' => [['Category','Coverage'], $coverage->map(fn ($r) => [$r->label, $r->percent === null ? 'No target' : $r->percent.'%'])],
            'category' => [['Category','Value (PHP)'], $parts->map(fn ($r) => [$r['label'],$r['formatted']])],
            'expiry' => [['Risk','Units'], collect($riskUnits)->map(fn ($r) => [$r['label'],\App\NumberFormat::qty($r['count'])])],
            'purchases' => [['Year','Ordered','Received'], collect($annualOrders)->map(fn ($r) => [$r['label'],\App\NumberFormat::qty($r['ordered']),\App\NumberFormat::qty($r['received'])])],
        };
    @endphp
    <div class="table-wrap plot-table"><table aria-label="{{ $label }}">
        <thead><tr>@foreach($columns as $column)<th scope="col" @class(['num'=>!$loop->first])>{{ $column }}</th>@endforeach</tr></thead>
        <tbody>@foreach($records as $record)<tr>@foreach($record as $cell)<td @class(['num'=>!$loop->first])>{{ $cell }}</td>@endforeach</tr>@endforeach</tbody>
    </table></div>
    @endif
@else
    <p class="empty">No data yet.</p>
@endif
