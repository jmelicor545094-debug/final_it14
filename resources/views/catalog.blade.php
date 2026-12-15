@extends('layout')
@section('title', ucfirst($type))
@section('content')
@include('partials.page', ['heading'=>ucfirst($type), 'action'=>auth()->user()->can('admin') ? ['/catalog/'.$type.'/edit', $type === 'suppliers' ? 'Add supplier' : 'Add category'] : null])

<section class="panel">
    <form class="filter" method="get">
        <label class="field">Search<input name="q" value="{{ request('q') }}" placeholder="Name"></label>
        <label class="field">Status<select name="status"><option value="">All statuses</option><option value="1" @selected(request('status') === '1')>Active</option><option value="0" @selected(request('status') === '0')>Inactive</option></select></label>
        <div class="actions"><button class="secondary">Apply filters</button><a href="{{ url('/catalog/'.$type) }}">Reset</a></div>
    </form>
    <div class="table-wrap"><table>
        <thead><tr><th>Name</th>
            @if($type === 'suppliers')<th>Contact</th><th>Delivery schedule</th>
            @else<th>Description</th>@endif
            <th>Status</th>@can('admin')<th class="no-print">Action</th>@endcan
        </tr></thead>
        <tbody>
            @forelse($rows as $row)
                <tr><td><strong>{{ $row->name }}</strong></td>
                    @if($type === 'suppliers')
                        <td>{{ $row->contact_person ?: '-' }}<small>{{ $row->phone }} {{ $row->email }}</small></td><td>{{ blank($row->delivery_schedule) ? 'Not specified' : $row->delivery_schedule }}</td>
                    @else<td>{{ $row->description ?: '—' }}</td>@endif
                    <td><span class="tag {{ $row->active ? 'good' : '' }}">{{ $row->active ? 'Active' : 'Inactive' }}</span></td>
                    @can('admin')<td class="no-print"><a href="{{ url('/catalog/'.$type.'/edit/'.$row->id) }}">Edit</a></td>@endcan
                </tr>
            @empty<tr><td colspan="10" class="empty">No matching records.</td></tr>@endforelse
        </tbody>
    </table></div>
    @include('partials.pages')
</section>
@endsection
