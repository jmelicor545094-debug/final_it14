@pushOnce('chart-scripts', 'order-status-style')
<link rel="stylesheet" href="{{ asset('order-status.css') }}">
@endPushOnce
@php
    [$statusLabel,$statusIcon] = match ($orderStatus) {
        'ordered' => ['Ordered','M4 12l5 5L20 6'],
        'partial' => ['Partially received','M4 12h16 M12 4v8'],
        'received' => ['Received','M4 12l5 5L20 6 M4 6h5'],
        'cancelled' => ['Cancelled','M6 6l12 12 M18 6L6 18'],
        default => ['Draft','M5 3h10l4 4v14H5z M14 3v5h5'],
    };
@endphp
<span class="tag order-status order-status-{{ $orderStatus }}" aria-label="Order status: {{ $statusLabel }}">
    <svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><path d="{{ $statusIcon }}"/></svg>
    {{ $statusLabel }}
</span>
