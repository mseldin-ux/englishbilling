<p>Hello {{ $facultyName }},</p>
@if($requirementsChanged)<p>Records changed your requested document set. Please review the updated requirements on your secure page.</p>
@elseif($invitationMessage)<p style="white-space: pre-line">{{ $invitationMessage }}</p>@endif
@if($documents)
    <p>{{ $reminder ? 'This is a reminder that we are still missing the following requested documents:' : 'Please upload the following requested documents:' }}</p>
<ul>
    @foreach($documents as $document)
        <li>{{ $document['name'] }} — due {{ $document['due_date'] }}
            @if($document['responses_needed'] !== null)
                ({{ $document['responses_needed'] }} response(s) still needed)
                @if($document['pending_recommenders'])<br>Awaiting: {{ implode(', ', $document['pending_recommenders']) }}@endif
            @endif
        </li>
    @endforeach
</ul>
@else
    <p>Use your secure page to review or replace documents previously submitted.</p>
@endif
@if($otherPendingRecommenders)<p>Other invited recommenders still awaiting a response: {{ implode(', ', $otherPendingRecommenders) }}.</p>@endif
<p><a href="{{ $uploadUrl }}">Open your secure faculty document page</a></p>
<p>This link expires {{ $expiresAt->format('M j, Y') }}.</p>
<p>If you have questions, please contact the Records office.</p>
