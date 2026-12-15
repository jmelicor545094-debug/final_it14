@extends('layout')
@section('title', 'Stock adjustment')
@section('content')
@include('partials.page', ['heading' => 'Stock adjustment', 'subtitle' => 'Record damage, disposal, or a verified difference in a batch count.'])
<form class="panel" method="post" action="{{ url('/adjustments') }}" data-stock-adjustment>
    @csrf
    <div class="fields">
        <label class="field full">Stock batch
            <select name="batch_id" required>
                <option value="">Select batch</option>
                @foreach($batches as $batch)
                    <option value="{{ $batch->id }}" data-item="{{ $batch->name }}"
                        data-lot="{{ $batch->lot ?? 'Not specified' }}" data-expiry="{{ $batch->expiry_date ?? 'Non-expiring' }}"
                        data-balance="{{ $batch->remaining }}" @selected(old('batch_id') == $batch->id)>
                        {{ $batch->name }} · {{ \App\Inventory::batchReference($batch->id) }} · @qty($batch->remaining) on hand{{ $batch->quarantined ? ' · Quarantined' : '' }}
                    </option>
                @endforeach
            </select>
        </label>
        <div class="panel full" data-adjustment-details role="status" hidden>
            <ul class="list">
                <li><span>Item</span><strong data-batch-detail="item"></strong></li>
                <li><span>Manufacturer lot</span><strong data-batch-detail="lot"></strong></li>
                <li><span>Expiry date</span><strong data-batch-detail="expiry"></strong></li>
                <li><span>Available to adjust</span><strong data-batch-detail="balance"></strong></li>
            </ul>
            <small>This is the quantity on hand. Expired and quarantined batches are unavailable for issue.</small>
        </div>
        <label class="field">Direction
            <select name="direction" required>
                <option value="">Choose a direction</option>
                <option value="increase" @selected(old('direction') === 'increase')>Increase</option>
                <option value="decrease" @selected(old('direction') === 'decrease')>Decrease</option>
            </select>
        </label>
        <label class="field">Quantity<input type="number" name="quantity" value="{{ old('quantity') }}" min="1" max="1000000" step="1" required></label>
        <label class="field">Reason
            <select name="reason" required>
                <option value="">Choose a reason</option>
                @foreach(\App\Inventory::ADJUSTMENT_REASONS as $key => $label)
                    <option value="{{ $key }}" @selected(old('reason') === $key)>{{ $label }}</option>
                @endforeach
            </select>
        </label>
        <label class="field full">
            <span data-adjustment-note-label>{{ old('reason') === 'other' ? 'Explanation (required)' : 'Note (optional)' }}</span>
            <textarea name="notes" maxlength="2000" aria-describedby="adjustment-note-help" @required(old('reason') === 'other')>{{ old('notes') }}</textarea>
            <small id="adjustment-note-help" @if(old('reason') !== 'other') hidden @endif>Describe why this adjustment is needed.</small>
        </label>
    </div>
    <div class="actions form-actions"><button class="primary" @disabled($batches->isEmpty())>Review adjustment</button><a class="button secondary" href="{{ url('/transactions/adjustment-history') }}">Cancel</a></div>
</form>
@endsection
