<div class="line-row" data-line="{{ $index }}">
    <label class="field">Item
        <select name="lines[{{ $index }}][item_id]" @if($type === 'order') data-order-item @endif required>
            <option value="">Select item</option>
            @foreach($items as $item)
                @if($type === 'order')
                    @if(old('item_scope') === 'all' || $item->available < $item->reorder_level || ($line['item_id'] ?? null) == $item->id)
                        @include('partials.order-item-option')
                    @endif
                @else
                    <option value="{{ $item->id }}" data-expiry="{{ (int) $item->expiry_tracked }}" data-batch-tracked="{{ (int) ($item->batch_tracked || $item->expiry_tracked) }}" @selected(($line['item_id'] ?? null) == $item->id)>
                        {{ $item->name }} · {{ $item->code }}@if(isset($item->ordered)) · @qty($item->ordered - $item->received) outstanding @elseif(isset($item->available)) · @qty($item->available) available @endif
                    </option>
                @endif
            @endforeach
        </select>
    </label>
    <label class="field">Quantity<input type="number" name="lines[{{ $index }}][quantity]" value="{{ $line['quantity'] ?? '' }}" min="1" max="1000000" step="1" required></label>
    @if($type === 'in')
        @php($selectedItem = $items->firstWhere('id', $line['item_id'] ?? null))
        <div class="field">
            <label for="lot-{{ $index }}">Lot / Batch Number</label>
            <input id="lot-{{ $index }}" name="lines[{{ $index }}][lot]" value="{{ is_scalar($line['lot'] ?? null) ? $line['lot'] : '' }}" maxlength="100" data-lot aria-describedby="lot-help" @required($selectedItem && ($selectedItem->batch_tracked || $selectedItem->expiry_tracked))>
        </div>
        <label class="field">Expiry date<input type="date" name="lines[{{ $index }}][expiry_date]" value="{{ is_scalar($line['expiry_date'] ?? null) ? $line['expiry_date'] : '' }}" data-expiry @required($selectedItem?->expiry_tracked)></label>
        <label class="field">Unit cost (PHP)<input type="number" name="lines[{{ $index }}][unit_cost]" value="{{ $line['unit_cost'] ?? '' }}" min="0" max="9999999" step="0.0001" required></label>
    @endif
    <button type="button" class="text-button" data-remove-line>Remove line</button>
</div>
