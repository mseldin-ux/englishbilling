Incomplete faculty requirements for {{ $setName }}:

@foreach($facultyRows as $row)
{{ $row['faculty_name'] }} ({{ $row['faculty_email'] }}) — due {{ $row['due_date'] }}
@if($row['missing'])
Missing: {{ implode(', ', $row['missing']) }}
@endif
@if($row['awaiting_review'])
Awaiting review: {{ implode(', ', $row['awaiting_review']) }}
@endif

@endforeach
