@php
    $tabs = \App\Navigation::tabs($officeUser);
    $section = \App\Navigation::module(request());
    $activeDestination = \App\Navigation::activeDestination(request());
    $isCurrent = fn ($path) => \App\RibbonLinks::destination($path) === $activeDestination;
    $icons = [
        'grid'=>'M3 4h18v16H3z M3 10h18 M10 4v16',
        'user'=>'M16 8a4 4 0 1 1-8 0 4 4 0 0 1 8 0 M4 21v-2a8 8 0 0 1 16 0v2',
        'in'=>'M4 14v6h16v-6 M12 2v13 M7 10l5 5 5-5',
        'out'=>'M4 14v6h16v-6 M12 15V2 M7 7l5-5 5 5',
        'box'=>'M3 7l9-4 9 4v11l-9 4-9-4z M3 7l9 4 9-4 M12 11v11',
        'list'=>'M5 3h14v18H5z M8 8h8 M8 12h8 M8 16h5',
        'clock'=>'M22 12a10 10 0 1 1-20 0 10 10 0 0 1 20 0 M12 6v7l4 2',
        'key'=>'M12 8a5 5 0 1 1-10 0 5 5 0 0 1 10 0 M11 11l9 9 2-2 M16 16l2-2',
        'print'=>'M7 8V3h10v5 M7 17H3V9h18v8h-4 M7 14h10v7H7z',
    ];
@endphp
<svg class="office-symbols" aria-hidden="true"><defs>
    @foreach($icons as $key => $path)<symbol id="office-{{ $key }}" viewBox="0 0 24 24"><path d="{{ $path }}"/></symbol>@endforeach
</defs></svg>
<div class="office-tools no-print">
    <header class="frame-head">
    <a class="frame-brand" href="{{ url('/') }}"><img class="brand-emblem" src="{{ asset('images/davao-medcare-mark.svg') }}" alt="" width="38" height="38"><span>Davao MedCare<small>Inventory System</small></span></a>
    <div class="phone-tools">
        <button type="button" data-disclose="filing-index" aria-controls="filing-index" aria-expanded="false">Menu</button>
        <strong data-section-name>{{ $section }}</strong>
        <button type="button" data-disclose="office-actions" aria-controls="office-actions" aria-expanded="false">Actions</button>
    </div>
    <nav class="office-tabs" id="filing-index" aria-label="Workspace sections">
        @foreach($tabs as $name => $groups)
            <a id="tab-{{ $name }}" href="{{ url($groups ? array_key_first(reset($groups)) : '/reports/stock') }}" data-tab="{{ $name }}" @if($name === $section) aria-current="page" @endif aria-controls="panel-{{ $name }}" class="{{ $name === $section ? 'selected' : '' }}">{{ $name }}</a>
        @endforeach
    </nav>
    <div class="display-tools">
        @if(request()->routeIs('dashboard'))
            <form class="year-control" method="get" action="{{ url('/') }}">
                @if(request('all_months') === '1')<input type="hidden" name="all_months" value="1">@endif
                <label for="dashboard-year">Year</label>
                <select id="dashboard-year" name="year" aria-label="Dashboard year">
                    @foreach(collect(range($currentYear - 1,$currentYear + 1))->push($year)->unique()->sort() as $option)
                        <option value="{{ $option }}" @selected($option === $year)>{{ $option }}</option>
                    @endforeach
                </select>
                <button class="secondary">Apply</button>
            </form>
        @endif
        @include('partials.theme-buttons')
    </div>
    </header>
    <div id="office-actions">
        @foreach($tabs as $name => $groups)
            <div class="ribbon" data-panel="{{ $name }}" id="panel-{{ $name }}" aria-labelledby="tab-{{ $name }}" @if($name !== $section) hidden @endif>
                @foreach($groups as $caption => $links)
                    <div class="ribbon-group"><div class="commands">
                        @foreach($links as $path => [$label,$icon])
                            <a href="{{ url($path) }}" @if($name === $section && $isCurrent($path)) aria-current="page" @endif><svg aria-hidden="true"><use href="#office-{{ $icon }}"/></svg>{{ $label }}</a>
                        @endforeach
                    </div><small>{{ $caption }}</small></div>
                @endforeach
            </div>
        @endforeach
    </div>
</div>
