Hello {{ $invitation->name }},

{{ $thirdPartyRequest->documentCase->faculty->displayName() }} has requested your help with {{ $thirdPartyRequest->documentType->name }}.
@if($dueDate)
Please respond by {{ \Carbon\Carbon::parse($dueDate)->format('M j, Y') }}.
@endif
@if($thirdPartyRequest->form_url)
Form: {{ $thirdPartyRequest->form_url }}
@endif
Private response link: {{ route('faculty.third-party.portal', $invitation->token()) }}

Please do not share this link. It expires on {{ $invitation->expires_at->format('M j, Y') }}.
