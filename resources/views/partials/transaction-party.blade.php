@php($party = \App\TransactionParty::describe($partyRecord))
@if($party['value'] === null)
    <span class="muted">-</span>
@else
    <span class="muted">{{ $party['label'] }}:</span>
    @if(!($fullParty ?? false) && mb_strlen($party['value']) > 180)
        <span class="reason-preview">{{ mb_substr($party['value'],0,180) }}...</span>
        <details><summary>Show more</summary><p>{{ $party['value'] }}</p></details>
    @else
        <span>{{ $party['value'] }}</span>
    @endif
@endif
@pushOnce('chart-scripts','transaction-party-style')
<style>
.transaction-party { min-width:0; overflow-wrap:anywhere; }
td.transaction-party { min-width:14rem; max-width:32rem; }
.transaction-party summary { cursor:pointer; text-decoration:underline; }
@media print {
    .transaction-party details > p { display:block !important; }
    .transaction-party details { content-visibility:visible !important; }
    .transaction-party:has(details) .reason-preview, .transaction-party summary { display:none !important; }
}
</style>
@endPushOnce
