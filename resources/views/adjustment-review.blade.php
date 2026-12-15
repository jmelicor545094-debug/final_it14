@extends('layout')
@section('title', 'Review stock adjustment')
@section('content')
@include('partials.document-print')
@include('partials.page', ['heading' => 'Review stock adjustment'])
<form class="panel" method="post" action="{{ url('/adjustments') }}" data-confirm="Post this stock adjustment and update the batch balance?">
    @csrf
    <input type="hidden" name="confirmation" value="{{ $confirmation }}">
    <ul class="list">
        <li><span>Item</span><strong>{{ $item->name }}</strong></li>
        <li><span>Internal Batch ID</span><strong>{{ \App\Inventory::batchReference($batch->id) }}</strong></li>
        <li><span>Manufacturer lot</span><strong>{{ $batch->lot ?? 'Not specified' }}</strong></li>
        <li><span>Expiry date</span><strong>{{ $batch->expiry_date ?? 'Non-expiring' }}</strong></li>
        <li><span>Current quantity</span><strong>@qty($batch->remaining)</strong></li>
        <li><span>Direction</span><strong>{{ ucfirst($data['direction']) }}</strong></li>
        <li><span>Adjustment quantity</span><strong>@qty($data['quantity'])</strong></li>
        <li><span>Resulting quantity</span><strong>@qty($batch->remaining + $delta)</strong></li>
        <li><span>Reason</span><strong>{{ \App\Inventory::ADJUSTMENT_REASONS[$data['reason']] }}</strong></li>
        @if(filled($data['notes'] ?? null))
            <li><span>{{ $data['reason'] === 'other' ? 'Explanation' : 'Note' }}</span><span>{{ $data['notes'] }}</span></li>
        @endif
    </ul>
    <div class="actions form-actions">
        <button class="primary">Confirm and post adjustment</button>
        <a class="button secondary" href="{{ url('/adjustments') }}">Edit adjustment</a>
    </div>
</form>
@include('partials.signatures')
@endsection
