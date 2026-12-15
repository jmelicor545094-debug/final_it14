<a class="button secondary no-print" href="{{ route('reports.export-all') }}" data-all-reports-open aria-haspopup="dialog" aria-controls="all-reports-dialog" aria-label="Export all reports">Export all reports</a>
<dialog id="all-reports-dialog" class="confirmation-dialog report-export-dialog no-print" aria-labelledby="all-reports-title" aria-describedby="all-reports-help">
    <h2 id="all-reports-title">Export all reports</h2>
    <p id="all-reports-help">Choose up to 366 days. Report-specific filters do not carry over. The default is the last 30 days in Manila time.</p>
    <form method="get" action="{{ route('reports.export-all') }}" data-all-reports-form class="combined-export no-print" aria-label="Export all reports">
        <label for="all-reports-from">From<input id="all-reports-from" type="date" name="from" value="{{ old('from',now('Asia/Manila')->subDays(29)->toDateString()) }}" required autofocus></label>
        <label for="all-reports-to">To<input id="all-reports-to" type="date" name="to" value="{{ old('to',\App\Inventory::today()) }}" required></label>
        <div class="actions"><button type="button" class="secondary" data-all-reports-close>Cancel</button><button type="submit" class="primary" aria-label="Download all reports">Download</button></div>
    </form>
</dialog>
@pushOnce('chart-scripts','combined-export-style')
<link rel="stylesheet" href="{{ asset('report-export.css') }}">
<script src="{{ asset('report-export.js') }}" defer></script>
@endPushOnce
