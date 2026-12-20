Hello {{ $facultyName }},

@if($documents)
{{ $reminder ? 'This is a reminder that we are still missing the following requested documents:' : 'Please upload the following requested documents:' }}
@foreach($documents as $document)
- {{ $document['name'] }} — due {{ $document['due_date'] }}
@endforeach
@else
Use your secure page to review or replace documents previously submitted.
@endif

Upload documents using your secure page:
{{ $uploadUrl }}
This link expires {{ $expiresAt->format('M j, Y') }}.

If you have questions, please contact the Records office.
