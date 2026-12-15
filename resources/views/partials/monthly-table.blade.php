<div class="table-wrap plot-table" id="monthly-movements-table">
<table aria-label="Monthly movements">
    <caption>Monthly movements - {{ $year }}</caption>
    <thead><tr><th scope="col">Month</th><th scope="col" class="num">In</th><th scope="col" class="num">Out</th><th scope="col" class="num">Net</th></tr></thead>
    <tbody>
        @foreach($displayMonths as $row)
        <tr><th scope="row">{{ $row['label'] }}</th>
            @foreach(['in','out','net'] as $key)
            <td class="num">@if($row[$key])@qty($row[$key])@else<span class="muted" aria-label="No posted units">&mdash;</span>@endif</td>
            @endforeach
        </tr>
        @endforeach
    </tbody>
    <tfoot><tr><th scope="row">Total</th>@foreach(['in','out','net'] as $key)<td class="num"><strong>@qty(array_sum(array_column($displayMonths,$key)))</strong></td>@endforeach</tr></tfoot>
</table>
</div>
