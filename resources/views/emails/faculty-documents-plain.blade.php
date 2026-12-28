Hello {{ $facultyName }},

@if($requirementsChanged)
Records changed your requested document set. Please review the updated requirements on your secure page.

@elseif($invitationMessage)
{{ $invitationMessage }}

@endif
@if($documents)
{{ $reminder ? 'This is a reminder that we are still missing the following requested documents:' : 'Please upload the following requested documents:' }}
@foreach($documents as $document)
- {{ $document['name'] }} — due {{ $document['due_date'] }}
@if($document['responses_needed'] !== null)
  {{ $document['responses_needed'] }} response(s) still needed.
@if($document['pending_recommenders'])
  Awaiting: {{ implode(', ', $document['pending_recommenders']) }}
@endif
@endif
@endforeach
@else
Use your secure page to review or replace documents previously submitted.
@endif

@if($otherPendingRecommenders)
Other invited recommenders still awaiting a response: {{ implode(', ', $otherPendingRecommenders) }}.

@endif
Upload documents using your secure page:
{{ $uploadUrl }}
This link expires {{ $expiresAt->format('M j, Y') }}.

If you have questions, please contact the Records office.
