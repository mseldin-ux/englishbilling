@extends('layouts.app')
@section('content')
<p><a href="{{ route('faculty-referrals.index') }}">All faculty referrals</a></p>
<h2>Faculty referral: {{ $referral->documentCase->faculty->displayName() }}</h2>
<p>Status: {{ str_replace('_', ' ', $referral->status) }}</p>
@if($errors->any())<div role="alert"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
@if($referral->status === 'approved')
    <p>Approved {{ $referral->approved_at?->format('M j, Y g:i A') }}.
        Finance notification: {{ $referral->finance_notified_at ? 'sent' : 'pending retry' }}.</p>
    <p><a href="{{ route('faculty-referrals.archive', $referral) }}">Download complete approved file as ZIP</a></p>
@endif
<dl>
    <dt>Referred by</dt><dd>{{ $referral->director_name }} — {{ $referral->director_title }}</dd>
    <dt>Position</dt><dd>{{ $referral->position }}</dd>
    <dt>Email</dt><dd>{{ $referral->documentCase->faculty->email }}</dd>
    <dt>Phone</dt><dd>{{ $referral->phone }}</dd>
    <dt>Other contact information</dt><dd>{{ $referral->other_contact }}</dd>
    <dt>College degree</dt><dd>{{ $referral->has_degree ? 'Yes' : 'No' }}</dd>
</dl>
<h3>Referral documents</h3>
<ul>
    @forelse($referral->attachments as $attachment)
        <li><a href="{{ route('faculty-referrals.download', [$referral, $attachment]) }}">{{ $attachment->original_name }}</a></li>
    @empty
        <li>No documents attached.</li>
    @endforelse
</ul>
@if($referral->contract_path)
    <p><a href="{{ route('faculty-referrals.contract.download', $referral) }}">Download personalized contract</a></p>
@endif
@if($progress['has_assignments'])
    <h3>Requirements and current status</h3>
    @foreach($progress['assignments'] as $assignment)
        <ul>
            @foreach($assignment['documents'] as $document)
                <li>{{ $document['type']->name }}:
                    {{ $document['missing'] ? 'Outstanding' : ($document['needs_review'] ? 'Awaiting review' : 'Received') }}
                    @if($document['third_party_request'])
                        ({{ $document['third_party_submitted_count'] }} of {{ $document['third_party_request']->required_count }} received)
                        <ul>
                            @foreach($document['third_party_request']->invitations as $person)
                                <li>{{ $person->name }} ({{ $person->email }}) —
                                    {{ $person->revoked_at ? 'replaced' : ($person->reopened ? 'correction requested' : ($person->submitted_at ? 'received' : 'awaiting response')) }}
                                </li>
                            @endforeach
                        </ul>
                    @endif
                    @if(auth()->user()->canManageFacultyDocuments() && $referral->documentCase->workflowRun?->status !== 'completed' && ! $document['type']->staff_provided && in_array($referral->status, ['collecting', 'corrections', 'approved'], true))
                        @if($document['third_party_request'])
                            @foreach($document['third_party_request']->invitations->whereNull('revoked_at')->whereNotNull('submitted_at')->where('reopened', false) as $invitation)
                                <details><summary>Request correction from {{ $invitation->name }}</summary>
                                    <form method="post" action="{{ route('faculty-referrals.corrections', $referral) }}">
                                        @csrf
                                        <input type="hidden" name="document_type_id" value="{{ $document['type']->id }}">
                                        <input type="hidden" name="invitation_id" value="{{ $invitation->id }}">
                                        <label>Instructions to recommender <textarea name="instructions" maxlength="4000" required></textarea></label>
                                        <button>Request recommender correction</button>
                                    </form>
                                </details>
                            @endforeach
                        @else
                            <details><summary>Request correction from candidate</summary>
                                <form method="post" action="{{ route('faculty-referrals.corrections', $referral) }}">
                                    @csrf
                                    <input type="hidden" name="document_type_id" value="{{ $document['type']->id }}">
                                    <label>Instructions to candidate <textarea name="instructions" maxlength="4000" required></textarea></label>
                                    <button>Request candidate correction</button>
                                </form>
                            </details>
                        @endif
                    @endif
                </li>
            @endforeach
        </ul>
    @endforeach
    <h3>Submitted documents and history</h3>
    <ul>
        @forelse($uploads as $upload)
            <li>{{ $upload->documentType->name }}:
                <a href="{{ route('faculty-referrals.documents.download', [$referral, $upload]) }}">{{ $upload->original_name }}</a>
                — {{ $upload->uploaded_at->format('M j, Y g:i A') }}
                @include('faculty.credential-details', ['upload' => $upload])
            </li>
        @empty
            <li>No submitted documents.</li>
        @endforelse
    </ul>
@endif
@if($referral->corrections->isNotEmpty())
    <h3>Correction history</h3>
    <ul>@foreach($referral->corrections as $correction)
        <li>{{ $correction->documentType->name }}@if($correction->invitation) — {{ $correction->invitation->name }}@endif:
            {{ $correction->instructions }} — {{ $correction->completed_at ? 'received' : 'outstanding' }}
            @unless($correction->notified_at) (notification pending retry) @endunless
        </li>
    @endforeach</ul>
@endif
@if($referral->approvals->isNotEmpty())
    <h3>Approval history</h3>
    <ul>@foreach($referral->approvals as $approval)
        <li>{{ $approval->approved_at->format('M j, Y g:i A') }} — {{ $approval->approver?->name ?? 'Former staff member' }}
            — Finance {{ $approval->finance_notified_at ? 'notified' : 'not yet notified' }}
        </li>
    @endforeach</ul>
@endif
@if($referral->documentCase->workflowRun)
    <h3>Workflow history</h3>
    <p>Workflow status: {{ $referral->documentCase->workflowRun->statusLabel() }}</p>
    <ul>@foreach($referral->documentCase->workflowRun->events->sortByDesc('id') as $event)
        <li>{{ $event->created_at->format('M j, Y g:i A') }} — {{ $event->actionLabel() }}
            @if($event->user) by {{ $event->user->name }}@endif
            @if($event->note): {{ $event->note }}@endif
        </li>
    @endforeach</ul>
@endif
@if(auth()->user()->canManageFacultyDocuments())
    <p><a href="{{ route('faculty.show', $referral->documentCase->faculty) }}">Faculty document record</a></p>
    @if($referral->status === 'awaiting_setup')
        <h3>Records setup and approval</h3>
        <form method="post" action="{{ route('faculty-referrals.setup', $referral) }}" enctype="multipart/form-data">
            @csrf
            <label>Level <select name="level" required>
                <option value="">Select</option>
                <option value="infant-toddler">Infant/Toddler</option><option value="early-childhood">Early Childhood</option>
                <option value="elementary">Elementary</option><option value="secondary">Secondary</option><option value="leadership">Leadership</option>
            </select></label>
            <label>Requirements <select name="pathway" required><option value="standard">Standard</option><option value="portfolio">Portfolio</option></select></label>
            <label>Due date <input type="date" name="due_date" min="{{ today()->toDateString() }}" value="{{ today()->addDays(30)->toDateString() }}" required></label>
            <label>Personalized contract <input type="file" name="contract" accept=".pdf,.doc,.docx" required></label>
            <button>Approve setup and invite candidate</button>
        </form>
    @elseif(in_array($referral->status, ['collecting', 'corrections'], true))
        <h3>Final Records approval</h3>
        <p>All required items must be received and each current file reviewed before approval.</p>
        @if($progress['all_reviewed'])
            <form method="post" action="{{ route('faculty-referrals.approve', $referral) }}">
                @csrf
                <button>Approve complete faculty file</button>
            </form>
        @endif
    @endif
@endif
@endsection
