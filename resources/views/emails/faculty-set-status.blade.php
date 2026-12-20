<p>The following faculty members have incomplete requirements for {{ $setName }}:</p>
<ul>
    @foreach($facultyRows as $row)
        <li>
            <strong>{{ $row['faculty_name'] }}</strong> ({{ $row['faculty_email'] }}) — due {{ $row['due_date'] }}
            @if($row['missing'])
                <br>Missing: {{ implode(', ', $row['missing']) }}
            @endif
            @if($row['awaiting_review'])
                <br>Awaiting review: {{ implode(', ', $row['awaiting_review']) }}
            @endif
        </li>
    @endforeach
</ul>
