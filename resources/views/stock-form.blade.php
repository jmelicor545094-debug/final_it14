@extends('layout')
@php($heading = $order ? 'Receive purchase order' : ($type === 'in' ? 'Stock-in' : 'Stock-out'))
@section('title', $heading)
@section('content')
@include('partials.page', ['heading' => $heading, 'subtitle' => $order ? $order->reference.' · '.$order->supplier : ($type === 'in' ? 'Record received batches and their acquisition costs.' : 'Issue stock for internal use by a person or department.')])
@if($items->isEmpty() || ($type === 'in' && !$order && $suppliers->isEmpty()))
    <div class="notice">An active item{{ $type === 'in' && !$order ? ' and supplier are' : ' is' }} required to post this movement.</div>
@endif
<form class="panel" method="post" action="{{ url($order ? '/orders/'.$order->id.'/receive' : '/stock/'.$type) }}"
      data-line-form data-confirm="{{ $type === 'in' ? 'Post this receipt and add the received quantities to inventory?' : 'Post this issue and deduct the issued quantities from inventory?' }}">
    @csrf
    <div class="fields">
        <label class="field">{{ $type === 'in' ? 'Receipt date' : 'Issue date' }}<input name="posted_on" type="date" value="{{ old('posted_on', \App\Inventory::today()) }}" max="{{ \App\Inventory::today() }}" required></label>
        @if($type === 'in' && !$order)
            <label class="field">Supplier<select name="supplier_id" required><option value="">Select supplier</option>@foreach($suppliers as $supplier)<option value="{{ $supplier->id }}" @selected(old('supplier_id') == $supplier->id)>{{ $supplier->name }}</option>@endforeach</select></label>
        @elseif($type === 'out')
            <label class="field">Requesting department / person<input name="requester" value="{{ old('requester') }}" maxlength="160" required></label>
        @endif
        <label class="field full">{{ $order ? 'Delivery notes or discrepancy reason' : 'Notes' }}
            <textarea name="notes" maxlength="2000" @if($order) aria-describedby="discrepancy-help" @endif>{{ old('notes') }}</textarea>
            @if($order)
                <small id="discrepancy-help">Required if any outstanding quantity is left undelivered.</small>
            @endif
        </label>
    </div>
    <div class="section-title form-actions"><h2>Items</h2><button class="secondary" type="button" data-add-line>Add line</button></div>
    @if($type === 'in')
        <p class="muted" id="lot-help">Enter the batch code printed on the product packaging or delivery document. Don’t make one up.</p>
        <p class="muted">Add a separate line for every lot number or expiry date, even for the same item. The system assigns each received line an internal batch ID.</p>
    @endif
    <div class="line-rows" data-lines>
        @foreach(old('lines', [0 => !$order && $type === 'in' ? ['item_id' => request()->integer('item_id')] : []]) as $index => $line)
            @include('partials.line', ['index' => $index, 'line' => $line])
        @endforeach
    </div>
    <template>@include('partials.line', ['index' => 'INDEX', 'line' => []])</template>
    <p class="muted">{{ $type === 'in' ? 'Expiry-tracked items require both fields. For non-expiring items, leave expiry blank and enter a lot number if batch tracking is enabled.' : 'Expiry-tracked items use FEFO. Non-expiring items use FIFO.' }}</p>
    <div class="actions form-actions">
        <button class="primary" @disabled($items->isEmpty() || ($type === 'in' && !$order && $suppliers->isEmpty()))>{{ $type === 'in' ? 'Post receipt' : 'Post issue' }}</button>
        <a class="button secondary" href="{{ url($order ? '/orders/'.$order->id : '/transactions/history') }}">Cancel</a>
    </div>
</form>
@endsection
