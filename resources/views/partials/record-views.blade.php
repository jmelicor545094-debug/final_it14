<nav class="adjustment-views record-views no-print" aria-label="{{ $adjustmentHistory ? 'Adjustment record view' : 'Transaction record view' }}">
    @foreach($views as $key => $label)
        <a href="{{ url()->query($path, array_replace(request()->except('export','print'), ['view'=>$key])) }}"
           @if($mode === $key) aria-current="page" @endif>{{ $label }} <span>@qty($viewCounts[$key])</span></a>
    @endforeach
</nav>
