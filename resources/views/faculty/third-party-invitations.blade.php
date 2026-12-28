@php
    $request = $document['third_party_request'];
    $dueDate = $request->documentCase->assignments()->whereHas('requirements', fn ($query) => $query->where('document_type_id', $request->document_type_id))->min('due_date');
    $key = $request->documentType->onboarding_key;
    $limit = $request->documentCase->referral ? ($key === 'recommendation' ? 5 : (str_starts_with($key ?? '', 'letter-') ? 1 : null)) : null;
@endphp
<p>Third-party responses: {{ $document['third_party_submitted_count'] }} of {{ $request->required_count }} required.
    Reminders every {{ $request->reminder_days }} day(s).
    @if($dueDate)Due {{ \Carbon\Carbon::parse($dueDate)->format('M j, Y') }}.@endif</p>
<ul>
    @foreach($request->invitations->whereNull('revoked_at') as $invitation)
        <li>{{ $invitation->name }} ({{ $invitation->email }}) —
            {{ $invitation->reopened ? 'response reopened' : ($invitation->submitted_at ? 'received' : 'awaiting response') }}
            @if($editable && ! $staff)
                <details>
                    <summary>Replace this person</summary>
                    <form method="post" action="{{ route('faculty.third-party.replace', [$token, $invitation]) }}">
                        @csrf
                        <label>Name <input name="name" required maxlength="255"></label>
                        <label>Email <input type="email" name="email" required maxlength="255"></label>
                        <button>Replace and revoke old link</button>
                    </form>
                </details>
            @endif
            @if($editable && $staff && ! $request->documentCase->referral && in_array($request->method, ['recommendation', 'letter'], true) && $invitation->submitted_at && ! $invitation->reopened)
                <form method="post" action="{{ route('faculty.third-party.reopen', [$faculty, $invitation]) }}">
                    @csrf
                    <button>Reopen response for changes</button>
                </form>
            @endif
        </li>
    @endforeach
</ul>
@if($staff)
    <details>
        <summary>Third-party response history</summary>
        <ul>
            @foreach($request->invitations as $pastInvitation)
                @foreach($pastInvitation->submissions->sortByDesc('id') as $submission)
                    <li>{{ $pastInvitation->name }}@if($pastInvitation->revoked_at) (replaced)@endif —
                        <a href="{{ route('faculty.uploads.download', [$faculty, $submission->upload]) }}">{{ $submission->upload->original_name }}</a>
                        — submitted {{ $submission->submitted_at->format('M j, Y g:i A') }}
                        @if($submission->upload->reviewed_at) — reviewed {{ $submission->upload->reviewed_at->format('M j, Y g:i A') }}@endif
                        @foreach($submission->attachments as $attachment)
                            <br>Attachment: <a href="{{ route('faculty.uploads.download', [$faculty, $attachment->upload]) }}">{{ $attachment->upload->original_name }}</a>
                        @endforeach
                    </li>
                @endforeach
            @endforeach
        </ul>
    </details>
@endif
@if(! $staff && $editable && ($limit === null || $request->invitations->whereNull('revoked_at')->count() < $limit))
    <form method="post" action="{{ route('faculty.third-party.invite', [$token, $request]) }}">
        @csrf
        @if($request->method === 'recommendation')
            <label>Faculty position <input name="position" value="{{ $request->position }}" maxlength="255" required></label>
        @endif
        <label>Third-party name <input name="name" maxlength="255" required></label>
        <label>Third-party email <input type="email" name="email" maxlength="255" required></label>
        <button>Invite third party</button>
    </form>
@endif
