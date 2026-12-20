@extends('layouts.app')

@section('content')
<h2>Faculty Document Tracking</h2>
<p><a href="{{ route('faculty.sets') }}">Manage document types and sets</a></p>

<section aria-label="Faculty document summary">
    <p><strong>Faculty records:</strong> {{ $facultyCount }}</p>
    <p><strong>With missing documents:</strong> {{ $outstandingCount }}</p>
</section>

<h3>Search and sort faculty</h3>
<form method="get" action="{{ route('faculty.index') }}">
    <label>Name or email
        <input type="search" name="search" value="{{ $filters['search'] ?? '' }}">
    </label>
    <label>Document set
        <select name="set_id">
            <option value="">All sets</option>
            @foreach($sets as $set)
                <option value="{{ $set->id }}" @selected((string)($filters['set_id'] ?? '') === (string)$set->id)>{{ $set->name }}@if($set->archived_at !== null) (Archived)@endif</option>
            @endforeach
        </select>
    </label>
    <label>Missing documents
        <select name="missing">
            <option value="">All</option>
            <option value="yes" @selected(($filters['missing'] ?? '') === 'yes')>Has missing documents</option>
            <option value="no" @selected(($filters['missing'] ?? '') === 'no')>No missing documents</option>
        </select>
    </label>
    <label>Review status
        <select name="review_status">
            <option value="">All</option>
            <option value="pending" @selected(($filters['review_status'] ?? '') === 'pending')>Needs review</option>
            <option value="reviewed" @selected(($filters['review_status'] ?? '') === 'reviewed')>All documents reviewed</option>
        </select>
    </label>
    <label>Sort by
        <select name="sort">
            @foreach(['name' => 'Name', 'email' => 'Email', 'due' => 'Due date', 'missing' => 'Missing status', 'review' => 'Review status'] as $value => $label)
                <option value="{{ $value }}" @selected(($filters['sort'] ?? 'name') === $value)>{{ $label }}</option>
            @endforeach
        </select>
    </label>
    <label>Direction
        <select name="direction">
            <option value="asc" @selected(($filters['direction'] ?? 'asc') === 'asc')>Ascending</option>
            <option value="desc" @selected(($filters['direction'] ?? '') === 'desc')>Descending</option>
        </select>
    </label>
    <button>Search</button>
    <a href="{{ route('faculty.index') }}">Clear</a>
</form>

<h3>Add faculty member</h3>
<form method="post" action="{{ route('faculty.store') }}">
    @csrf
    <label>First name <input name="first_name" value="{{ old('first_name') }}" required maxlength="100"></label>
    <label>Last name <input name="last_name" value="{{ old('last_name') }}" required maxlength="100"></label>
    <label>Email <input type="email" name="email" value="{{ old('email') }}" required maxlength="255"></label>
    <button>Create faculty record</button>
</form>

<h3>Faculty</h3>
<p>{{ $faculty->total() }} matching faculty record(s).</p>
<table>
    <thead>
        <tr><th>Name</th><th>Email</th><th>Document sets</th><th>Missing</th><th>Review status</th><th>Link</th></tr>
    </thead>
    <tbody>
    @forelse($faculty as $person)
        @php($personProgress = $progress[$person->id])
        <tr>
            <td><a href="{{ route('faculty.show', $person) }}">{{ $person->last_name }}, {{ $person->first_name }}</a></td>
            <td>{{ $person->email }}</td>
            <td>
                @forelse($personProgress['assignments'] as $assignmentStatus)
                    <div>
                        {{ $assignmentStatus['assignment']->set->name }}
                        — due {{ $assignmentStatus['assignment']->due_date->format('M j, Y') }}
                        — {{ $assignmentStatus['complete'] ? 'Reviewed' : ($assignmentStatus['missing_count'] ? $assignmentStatus['missing_count'].' missing' : 'Needs review') }}
                    </div>
                @empty
                    No sets assigned
                @endforelse
            </td>
            <td>{{ $personProgress['missing_count'] }}</td>
            <td>
                @if($personProgress['missing_count'])
                    {{ $personProgress['missing_count'] }} missing
                    @if($personProgress['unreviewed_count']) — {{ $personProgress['unreviewed_count'] }} needs review @endif
                @elseif($personProgress['unreviewed_count'])
                    {{ $personProgress['unreviewed_count'] }} needs review
                @else
                    {{ $personProgress['has_assignments'] ? 'All reviewed' : 'Not assigned' }}
                @endif
            </td>
            <td>
                @if($person->hasUsableUploadLink())
                    Active until {{ $person->upload_token_expires_at->format('M j, Y') }}
                @elseif($person->upload_token_hash)
                    Expired or revoked
                @else
                    Not issued
                @endif
            </td>
        </tr>
    @empty
        <tr><td colspan="6">No faculty matched these filters.</td></tr>
    @endforelse
    </tbody>
</table>
{{ $faculty->links() }}
@endsection
