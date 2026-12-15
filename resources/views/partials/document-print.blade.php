@pushOnce('chart-scripts','print-ledger')
<link rel="stylesheet" href="{{ asset('ledger.css') }}">
<link rel="stylesheet" href="{{ asset('print.css') }}" media="print">
<script>
    // Engines that expose margin-box rules print the footer through @page.
    if ('CSSMarginRule' in window) document.documentElement.classList.add('print-margin-boxes');
</script>
@endPushOnce
<header class="print-only ledger-heading {{ $landscape ?? false ? 'ledger-landscape' : 'ledger-portrait' }}">
    <div><strong><img class="brand-emblem" src="{{ asset('images/davao-medcare-mark.svg') }}" alt="" width="38" height="38">Davao MedCare Inventory System</strong><time>{{ now('Asia/Manila')->format('d M Y, g:i A') }} · Philippine time</time></div>
    <p>Prepared by {{ auth()->user()->name }} ({{ auth()->user()->can('admin') ? 'Administrator' : 'Inventory Staff' }})</p>
    @if(isset($printExpiryWindow))<p>Near-expiry window: {{ $printExpiryWindow }} days</p>@endif
    @if(filled($printDetailsLegend ?? null))<p>{{ $printDetailsLegend }}</p>@endif
    <p>Filters applied: {{ collect($printFilters ?? [])->filter(fn ($v) => filled($v))->map(fn ($v,$k) => $k.' = '.$v)->implode(' · ') ?: 'None' }}</p>
</header>
<footer class="print-only ledger-footer">Davao MedCare Inventory System - Confidential: internal use</footer>
