<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'Dashboard') &middot; Davao MedCare</title>
    @include('partials.appearance-head')
    <link rel="stylesheet" href="{{ asset('medcare.css') }}">
    <noscript><style>.office-tools .ribbon[hidden] { display: flex; }</style></noscript>
    @stack('chart-scripts')
    <script src="{{ asset('dashboard.js') }}" defer></script>
    <script src="{{ asset('medcare.js') }}" defer></script>
    <script src="{{ asset('office-shell.js') }}" defer></script>
</head>
<body>
<a class="skip-link" href="#main">Skip to content</a>
@php
    $officeUser = auth()->user();
    $officeRole = $officeUser->can('admin') ? 'Administrator' : 'Inventory Staff';
    $officeTime = now('Asia/Manila');
@endphp
<div class="app" data-office-shell>
    @include('partials.office-ribbon')
    <main class="content" id="main" tabindex="-1">
        @include('partials.feedback')
        @yield('content')
    </main>
    <footer class="office-status no-print">
        @if(($rows ?? null) instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator)
            <span>@qty($rows->total()) matching records</span>
        @elseif(isset($items) && is_int($items))
            <span>@qty($items) items</span>
        @endif
        @if(isset($total) && is_numeric($total))
            <span>Filtered value @money($total)</span>
        @elseif(isset($value) && is_numeric($value))
            <span>Inventory value @money($value)</span>
        @endif
        <time datetime="{{ $officeTime->toIso8601String() }}">Davao City · {{ $officeTime->format('M j, Y · g:i A') }}</time>
        <div class="identity">
            <a href="{{ url('/account') }}"><strong>{{ $officeUser->name }}</strong><small>{{ $officeRole }}</small></a>
            <form method="post" action="{{ url('/logout') }}">@csrf<button class="secondary">Sign out</button></form>
        </div>
    </footer>
</div>
@include('partials.confirmation-dialog')
</body>
</html>
