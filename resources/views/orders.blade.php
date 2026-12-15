@extends('layout')
@section('title', 'Purchase orders')
@section('content')
@include('partials.page', ['heading' => 'Purchase orders', 'subtitle' => 'Replenish low-stock inventory and track incoming deliveries.'])
<section class="panel">
    <form class="filter">
        <label class="field">Search<input name="q" value="{{ request('q') }}" placeholder="Reference or supplier"></label>
        <label class="field">Status<select name="status"><option value="">All statuses</option>
            @foreach(['draft'=>'Draft','ordered'=>'Ordered','partial'=>'Partially received','received'=>'Received','cancelled'=>'Cancelled'] as $key => $label)<option value="{{ $key }}" @selected(request('status') === $key)>{{ $label }}</option>@endforeach
        </select></label>
        <div class="actions"><button class="secondary">Apply filters</button><a href="{{ url('/orders') }}">Reset</a></div>
    </form>
    <div class="table-wrap"><table><thead><tr><th>Reference</th><th>Supplier</th><th>Status</th><th>Created</th></tr></thead><tbody>
    @forelse($rows as $row)
        <tr><td><a class="mono" href="{{ url('/orders/'.$row->id) }}">{{ $row->reference }}</a></td><td>{{ $row->supplier }}</td><td>@include('partials.order-status', ['orderStatus'=>$row->status])</td><td>{{ substr($row->created_at, 0, 10) }}</td></tr>
    @empty<tr><td colspan="4" class="empty">No purchase orders match your filters.</td></tr>@endforelse
    </tbody></table></div>
    @include('partials.pages')
</section>
@endsection
