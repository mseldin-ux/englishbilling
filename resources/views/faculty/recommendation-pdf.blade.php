<!doctype html>
<html lang="en"><head><meta charset="utf-8"><style>body{font-family:DejaVu Sans,sans-serif;font-size:10pt} table{width:100%;border-collapse:collapse} th,td{border:1px solid #444;padding:5px;text-align:left;vertical-align:top} p{white-space:pre-wrap}</style></head>
<body>
<h1>Faculty Recommendation</h1>
<p>Faculty candidate: {{ $data['faculty_name'] }}<br>Position: {{ $data['position'] }}<br>
Recommender: {{ $data['name'] }}<br>Title / organization: {{ $data['organization'] }}</p>
<h2>Professional relationship</h2><p>{{ $data['relationship'] }}</p>
<table><thead><tr><th>Area</th><th>Response</th><th>Comments</th></tr></thead><tbody>
@foreach($areas as $key => $label)
    <tr><td>{{ $label }}</td><td>{{ $data['areas'][$key]['choice'] === 'can_comment' ? 'Can comment' : 'No comment' }}</td><td>{{ $data['areas'][$key]['comment'] ?? '' }}</td></tr>
@endforeach
</tbody></table>
<h2>Additional comments</h2><p>{{ $data['additional_comments'] ?? '' }}</p>
<p>Typed signature: {{ $data['signature'] }}<br>Submitted: {{ \Carbon\Carbon::parse($data['submitted_at'])->setTimezone(config('app.timezone'))->format('Y-m-d H:i T') }}</p>
</body></html>
