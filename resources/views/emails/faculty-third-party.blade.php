<p>Hello {{ $invitation->name }},</p>
<p>{{ $thirdPartyRequest->documentCase->faculty->displayName() }} has requested your help with
    {{ $thirdPartyRequest->documentType->name }}.</p>
@if($dueDate)<p>Please respond by {{ \Carbon\Carbon::parse($dueDate)->format('M j, Y') }}.</p>@endif
@if($thirdPartyRequest->form_url)<p>Form: <a href="{{ $thirdPartyRequest->form_url }}">{{ $thirdPartyRequest->form_url }}</a></p>@endif
<p><a href="{{ route('faculty.third-party.portal', $invitation->token()) }}">Open your private response link</a></p>
<p>Please do not share this link. It expires on {{ $invitation->expires_at->format('M j, Y') }}.</p>
