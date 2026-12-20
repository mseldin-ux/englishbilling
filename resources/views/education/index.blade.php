@extends('layouts.app')
@section('content')
<script src="{{ asset('js/records.js') }}?v={{ hash_file('sha256', public_path('js/records.js')) }}" defer></script>
<h2>Student Records — {{ number_format($students->total()) }} matching rows</h2>
@include('records.search', ['action' => route('education.index')])
<p>All search conditions must match. Ranges include both endpoints.</p>
<p>{{ number_format($students->total()) }} matching student records</p>
<div style="overflow:auto">
    <table>
        <thead>
            <tr><th>Student ID</th><th>Name</th><th>Email</th><th>Cohort</th><th>Certification Program</th><th>Account Flag</th><th>Actions</th></tr>
        </thead>
        <tbody>
        @forelse($students as $student)
            <tr>
                <td>{{ $student->id }}</td>
                <td>{{ $student->displayName() ?: 'Unnamed Learner' }}</td>
                <td>{{ $student->emailaddr }}</td>
                <td>{{ $student->cohort }}</td>
                <td>{{ $student->program?->program }}</td>
                <td>
                    @if($student->flag > 0)
                        <span role="img" aria-label="Account flagged" title="Account flagged">&#9873;</span>
                    @else
                        Not flagged
                    @endif
                </td>
                <td><a href="{{ route('education.edit', $student) }}">Edit</a></td>
            </tr>
        @empty
            <tr><td colspan="7">No matching student records.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
{{ $students->links() }}
<script type="application/json" id="records-fields">@json($fields)</script>
<script type="application/json" id="records-statuses">@json($accessStatuses)</script>
<script type="application/json" id="records-programs">@json($programs)</script>
<script type="application/json" id="records-search-fields">@json($searchFields)</script>
<script type="application/json" id="records-initial-filters">@json($filters)</script>
@endsection
