@extends('layout')
@section('title', 'Expiry cleanup preview')
@section('content')
@include('partials.page', ['heading' => 'Expiry cleanup preview', 'subtitle' => 'Quarantine up to 100 expired batches per run. Batch balances and transaction history are retained.'])
<section class="panel">
    <div class="table-wrap"><table><thead><tr><th>Item</th><th>Internal Batch ID</th><th>Manufacturer lot</th><th>Expiry date</th><th class="num">Units on hand</th><th>Proposed action</th></tr></thead><tbody>
    @forelse($rows as $row)
        <tr><td>{{ $row->name }}</td><td>{{ \App\Inventory::batchReference($row->id) }}</td><td>{{ $row->lot ?? 'Not specified' }}</td><td>{{ $row->expiry_date }}</td><td class="num">@qty($row->remaining)</td><td>Quarantine</td></tr>
    @empty<tr><td colspan="6" class="empty">No expired batches are awaiting cleanup.</td></tr>@endforelse
    </tbody></table></div>
    @if($rows->isNotEmpty())
        <form class="stack form-actions" method="post" action="{{ url('/expiry/cleanup') }}" data-confirm="Quarantine the expired batches listed in this preview?">
            @csrf
            <input type="hidden" name="preview" value="{{ $previewToken }}">
            <label class="inline-check"><input type="checkbox" name="confirm" value="1" required> I confirm quarantining these @qty($rows->count()) batches.</label>
            <div class="actions"><button class="danger">Run cleanup</button><a class="button secondary" href="{{ url('/reports/expiry') }}">Back to expiry watch</a></div>
        </form>
    @else<a class="button secondary form-actions" href="{{ url('/reports/expiry') }}">Back to expiry watch</a>@endif
</section>
@endsection
