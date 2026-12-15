@extends('layout')
@section('title', 'Purchase order')
@section('content')
@include('partials.document-print')
@php
    $outstanding = $items->sum(fn ($item) => max(0, $item->ordered - $item->received));
    $canReceive = auth()->user()->can('admin') && $outstanding > 0 && in_array($order->status, ['ordered','partial'], true);
    $orderDate = $order->created_at ? \Carbon\CarbonImmutable::parse($order->created_at, 'UTC')->setTimezone('Asia/Manila')->format('Y-m-d') : 'Not specified';
@endphp
<header class="page-header purchase-order-header">
    <div class="order-heading">
        <h1>Purchase order {{ $order->reference }}</h1>
        <p class="muted order-meta">{{ $order->supplier }} &middot; {{ $orderDate }}</p>
        @include('partials.order-status', ['orderStatus'=>$order->status])
        @if($outstanding === 0 && in_array($order->status, ['ordered','partial','received'], true))<p class="muted">All items received</p>@endif
    </div>
    <div class="actions no-print">
        <a class="button secondary" href="{{ url('/orders') }}">All orders</a>
        @if($canReceive)<a class="button primary receive-delivery" data-keep-in-header href="{{ url('/orders/'.$order->id.'/receive') }}">Receive delivery</a>@endif
        <button class="secondary" type="button" data-print>Print order</button>
    </div>
</header>
<section class="panel">
    @if($order->notes)<p class="muted">{{ $order->notes }}</p>@endif
    <div class="table-wrap"><table><thead><tr><th>Item</th><th class="num">Ordered</th><th class="num">Received</th><th class="num">Outstanding</th></tr></thead><tbody>
    @foreach($items as $item)<tr><td>{{ $item->name }}<small>{{ $item->code }}</small></td><td class="num">@qty($item->ordered)</td><td class="num">@qty($item->received)</td><td class="num">{{ $order->status === 'cancelled' ? '—' : \App\NumberFormat::qty($item->ordered - $item->received) }}</td></tr>@endforeach
    </tbody></table></div>
</section>
@if(in_array($order->status, ['draft','ordered','partial'], true))
<section class="panel no-print">
    <h2>Order actions</h2>
    @if($order->status === 'draft')
        <form method="post" action="{{ url('/orders/'.$order->id.'/status') }}" data-confirm="Mark this purchase order as ordered?">
            @csrf<input type="hidden" name="status" value="ordered"><button class="primary">Confirm as ordered</button>
        </form>
    @endif
    <form class="stack form-actions" method="post" action="{{ url('/orders/'.$order->id.'/status') }}" data-confirm="Cancel the outstanding purchase order quantities?">
        @csrf<input type="hidden" name="status" value="cancelled">
        <label class="field">Cancellation reason<input name="reason" maxlength="2000" required></label>
        <div><button class="danger">Cancel order</button></div>
    </form>
</section>
@endif
<div class="split equal">
    <section class="panel"><h2>Delivery receipts</h2><ul class="list">
        @forelse($receipts as $receipt)<li><a class="mono" href="{{ url('/transactions/'.$receipt->id) }}">{{ $receipt->reference }}</a><small>{{ $receipt->posted_on }}</small></li>
        @empty<li class="empty">No deliveries posted.</li>@endforelse
    </ul></section>
    <section class="panel"><h2>Order history</h2><ul class="list">
        @foreach($history as $entry)
            @php($data = json_decode($entry->details ?: '{}', true))
            <li><span>{{ ucfirst(str_replace('_', ' ', $entry->action)) }}@if(isset($data['status'])) · @include('partials.order-status', ['orderStatus'=>$data['status']])@endif <small>{{ $entry->actor }}</small>
                @if($data['notes'] ?? $data['reason'] ?? null)<br>{{ $data['notes'] ?? $data['reason'] }}@endif
                @foreach($data['outstanding'] ?? [] as $itemId => $quantity)
                    <br><small>{{ $items->get($itemId)?->code ?? 'Item '.$itemId }} · @qty($quantity) outstanding</small>
                @endforeach
                </span><small>{{ $entry->created_at }}</small></li>
        @endforeach
    </ul></section>
</div>
@include('partials.signatures')
@endsection
