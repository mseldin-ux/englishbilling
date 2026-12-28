<!doctype html>
<html lang="en"><head><meta charset="utf-8"><style>body{font-family:DejaVu Sans,sans-serif;font-size:10pt}table{width:100%;border-collapse:collapse}th,td{border:1px solid #444;padding:5px;text-align:left}p{white-space:pre-wrap}</style></head>
<body>
<h1>{{ $type->name }}</h1>
<p>Faculty member: {{ $faculty->displayName() }}<br>Position: {{ $referral->position }}</p>
@if($key === 'pd-chart')
    <table><thead><tr><th>Date</th><th>Description / title / location</th><th>Activity</th><th>Hours</th></tr></thead><tbody>
    @foreach($data['entries'] as $entry)
        <tr><td>{{ $entry['date'] }}</td><td>{{ $entry['description'] }}</td><td>{{ $entry['activity'] }}</td><td>{{ $entry['hours'] }}</td></tr>
    @endforeach
    </tbody></table>
    <p>Total hours: {{ collect($data['entries'])->sum('hours') }}</p>
@else
    <p>{{ $data['essay'] }}</p>
@endif
</body></html>
