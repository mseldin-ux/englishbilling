<!doctype html>
<html lang="en"><head><meta charset="utf-8"><style>body{font-family:DejaVu Sans,sans-serif;font-size:10pt}p{white-space:pre-wrap}</style></head>
<body>
<h1>Faculty support letter</h1>
<p>Faculty candidate: {{ $data['faculty_name'] }}<br>Position: {{ $data['position'] }}<br>
Recommender: {{ $data['name'] }}<br>Title / organization: {{ $data['organization'] ?? '' }}</p>
<p>{{ $data['response'] }}</p>
<p>Typed signature: {{ $data['signature'] }}<br>Submitted: {{ \Carbon\Carbon::parse($data['submitted_at'])->setTimezone(config('app.timezone'))->format('Y-m-d H:i T') }}</p>
</body></html>
