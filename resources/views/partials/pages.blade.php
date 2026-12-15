@php
    $current = $rows->currentPage();
    $last = $rows->lastPage();
    $pageItems = [];
    if ($last <= 7) {
        $pageItems = range(1, $last);
    } else {
        $pageItems[] = 1;
        $start = max(2, $current - 1);
        $end = min($last - 1, $current + 1);
        if ($start > 2) $pageItems[] = null;
        for ($page = $start; $page <= $end; $page++) $pageItems[] = $page;
        if ($end < $last - 1) $pageItems[] = null;
        $pageItems[] = $last;
    }
    $perPage = (int) $rows->perPage();
@endphp
<nav class="pagination compact-pagination" aria-label="Pagination">
    <span class="pagination-showing">Showing @qty($rows->firstItem() ?? 0) to @qty($rows->lastItem() ?? 0) of @qty($rows->total()) records</span>

    <div class="pagination-desktop">
        @if($rows->previousPageUrl())
            <a href="{{ $rows->previousPageUrl() }}" rel="prev" aria-label="Go to previous page">&lsaquo; Previous</a>
        @else
            <span class="disabled" aria-disabled="true">&lsaquo; Previous</span>
        @endif
        @foreach($pageItems as $page)
            @if($page === null)
                <span class="ellipsis" aria-hidden="true">&hellip;</span>
            @elseif($page === $current)
                <span aria-current="page" class="current-page">{{ $page }}</span>
            @else
                <a href="{{ $rows->url($page) }}" aria-label="Go to page {{ $page }}">{{ $page }}</a>
            @endif
        @endforeach
        @if($rows->nextPageUrl())
            <a href="{{ $rows->nextPageUrl() }}" rel="next" aria-label="Go to next page">Next &rsaquo;</a>
        @else
            <span class="disabled" aria-disabled="true">Next &rsaquo;</span>
        @endif
    </div>

    <div class="pagination-phone">
        @if($rows->previousPageUrl())<a href="{{ $rows->previousPageUrl() }}" rel="prev" aria-label="Go to previous page">&lsaquo; Previous</a>@else<span class="disabled" aria-disabled="true">&lsaquo; Previous</span>@endif
        <span aria-current="page">Page @qty($current) of @qty($last)</span>
        @if($rows->nextPageUrl())<a href="{{ $rows->nextPageUrl() }}" rel="next" aria-label="Go to next page">Next &rsaquo;</a>@else<span class="disabled" aria-disabled="true">Next &rsaquo;</span>@endif
    </div>

    <form class="rows-per-page" method="get">
        @foreach(request()->except(['page','per_page','export','print']) as $key => $value)
            @if(is_scalar($value))<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endif
        @endforeach
        <label for="rows-per-page">Rows per page</label>
        <select id="rows-per-page" name="per_page">
            @if(! in_array($perPage, [10,25,50,100], true))<option value="" selected>{{ $perPage }}</option>@endif
            @foreach([10,25,50,100] as $option)
                <option value="{{ $option }}" @selected($perPage === $option)>@qty($option)</option>
            @endforeach
        </select>
        <button type="submit" class="secondary">Apply</button>
    </form>

    @if($last > 20)
    <form class="go-to-page" method="get">
        @foreach(request()->except(['page','per_page','export','print']) as $key => $value)
            @if(is_scalar($value))<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endif
        @endforeach
        @if(request('per_page'))<input type="hidden" name="per_page" value="{{ request('per_page') }}">@endif
        <label for="go-to-page">Go to page</label>
        <input id="go-to-page" name="page" type="number" inputmode="numeric" min="1" max="{{ $last }}" value="{{ $current }}">
        <button type="submit" class="secondary">Go</button>
    </form>
    @endif
</nav>
