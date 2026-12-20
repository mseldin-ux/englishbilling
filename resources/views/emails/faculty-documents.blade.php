<p>Hello {{ $facultyName }},</p>
@if($documents)
    <p>{{ $reminder ? 'This is a reminder that we are still missing the following requested documents:' : 'Please upload the following requested documents:' }}</p>
<ul>
    @foreach($documents as $document)
        <li>{{ $document['name'] }} — due {{ $document['due_date'] }}</li>
    @endforeach
</ul>
@else
    <p>Use your secure page to review or replace documents previously submitted.</p>
@endif
<p><a href="{{ $uploadUrl }}">Open your secure faculty document page</a></p>
<p>This link expires {{ $expiresAt->format('M j, Y') }}.</p>
<p>If you have questions, please contact the Records office.</p>
