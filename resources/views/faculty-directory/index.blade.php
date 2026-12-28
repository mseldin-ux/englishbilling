@extends('layouts.app')
@section('content')
<h2>Faculty Directory</h2>
<p><a href="{{ route('faculty-directory.create') }}">Add faculty</a> |
    <a href="{{ route('faculty-directory.reviews') }}">Review imports and possible matches ({{ $pending }})</a></p>
<form method="get" action="{{ route('faculty-directory.index') }}" class="faculty-directory-filter">
    <label>Search <input name="search" value="{{ $filters['search'] ?? '' }}" placeholder="Name, contact, position or qualification"></label>
    <label>Status <select name="status"><option value="">All current entries</option>
        @foreach(['active' => 'Active', 'inactive' => 'Inactive', 'deleted' => 'Deleted'] as $value => $label)
            <option value="{{ $value }}" @selected(($filters['status'] ?? '') === $value)>{{ $label }}</option>
        @endforeach
    </select></label>
    <label>Working program <select name="program"><option value="">All programs</option>
        @foreach(\App\Models\FacultyDirectory::PROGRAMS as $value => $label)<option value="{{ $value }}" @selected(($filters['program'] ?? '') === $value)>{{ $label }}</option>@endforeach
    </select></label>
    <label>Role <select name="role"><option value="">All roles</option>
        @foreach(\App\Models\FacultyDirectory::ROLES as $value => $label)<option value="{{ $value }}" @selected(($filters['role'] ?? '') === $value)>{{ $label }}</option>@endforeach
    </select></label>
    <button>Search</button>
    <a href="{{ route('faculty-directory.index') }}">Clear</a>
</form>
<p>{{ $people->total() }} matching entries.</p>
<div class="table-scroll"><table>
    <thead><tr><th>Name</th><th>Status</th><th>Personal email</th><th>CGMS email</th><th>Phone</th><th></th></tr></thead>
    <tbody>
    @forelse($people as $person)
        <tr><td>@if($person->trashed()){{ $person->name }}@else<a href="{{ route('faculty-directory.edit', $person) }}">{{ $person->name }}</a>@endif</td>
            <td>{{ ucfirst($person->status ?? 'Not specified') }}</td><td>{{ $person->personal_email }}</td><td>{{ $person->cgms_email }}</td><td>{{ $person->phone }}</td>
            <td>@if($person->trashed())<form method="post" action="{{ route('faculty-directory.restore', $person->id) }}">@csrf<button>Restore</button></form>@endif</td></tr>
    @empty
        <tr><td colspan="6">No matching entries.</td></tr>
    @endforelse
    </tbody>
</table></div>
{{ $people->links() }}
@endsection
