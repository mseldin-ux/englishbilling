@extends('layouts.app')

@section('content')
<div class="faculty-detail">
<p><a href="{{ route('faculty.index') }}">Back to faculty search</a> | <a href="{{ route('faculty.sets') }}">Manage document sets</a></p>
<h2>{{ $faculty->first_name }} {{ $faculty->last_name }}</h2>
@php($currentCase = $faculty->documentCases->firstWhere('id', $currentCaseId))
@if($currentCase?->referral)
    <p><a href="{{ route('faculty-referrals.show', $currentCase->referral) }}">Onboarding review and final approval</a></p>
@endif

<h3>Faculty information</h3>
<form method="post" action="{{ route('faculty.update', $faculty) }}" class="faculty-info">
    @csrf
    @method('patch')
    <label>First name <input name="first_name" value="{{ $faculty->first_name }}" required maxlength="100"></label>
    <label>Last name <input name="last_name" value="{{ $faculty->last_name }}" required maxlength="100"></label>
    <label>Email <input type="email" name="email" value="{{ $faculty->email }}" required maxlength="255"></label>
    <button>Save faculty information</button>
</form>

<h3>Document progress</h3>
<p>
    Missing document types: <strong>{{ $currentProgress['missing_count'] }}</strong>;
    uploaded documents awaiting review: <strong>{{ $currentProgress['unreviewed_count'] }}</strong>.
</p>

<h3>Assigned document sets</h3>
@forelse($progress['assignments']->sortByDesc(fn ($status) => $status['assignment']->case_id === $currentCaseId) as $assignmentStatus)
    @php($assignment = $assignmentStatus['assignment'])
    @php($editable = in_array($assignment->documentCase?->workflowRun?->status, ['active', 'paused'], true) && $assignment->documentCase?->referral?->status !== 'approved')
    @php($isCurrent = $assignment->case_id === $currentCaseId)
    @php($onboarding = $assignment->documentCase?->referral)
    @php($canReplace = $isCurrent && $assignment->documentCase?->workflowRun?->status === 'active' && ($onboarding ? $onboarding->status === 'collecting' && ($onboarding->pathway === 'portfolio' || in_array($onboarding->level, ['infant-toddler', 'early-childhood'], true)) : $availableSets->isNotEmpty()))
    <section @class(['faculty-set', 'faculty-set-current' => $isCurrent])>
        <p class="faculty-set-label">{{ $isCurrent ? 'Current document set' : 'Previous document set' }}</p>
        <h4>{{ $assignment->set->name }}@if($assignment->set->archived_at !== null) <small>(Archived)</small>@endif</h4>
        <p>{{ $assignment->set->description }}</p>
        <p>
            Status: <strong>{{ $assignmentStatus['complete'] ? 'All documents reviewed' : ($assignmentStatus['missing_count'] ? $assignmentStatus['missing_count'].' missing' : 'Awaiting review') }}</strong>
        </p>
        @if($canReplace)
            <details class="faculty-replace">
                <summary>Replace existing document set</summary>
                <p>Existing submissions and their history are retained. The candidate will be notified of the updated requirements.</p>
                <form method="post" action="{{ route('faculty.assignments.replace', [$faculty, $assignment]) }}">
                    @csrf
                    @if($onboarding)
                        <label>Replacement pathway
                            <select name="pathway" required>
                                @if($onboarding->pathway !== 'standard')<option value="standard">Standard</option>@endif
                                @if($onboarding->pathway !== 'portfolio' && in_array($onboarding->level, ['infant-toddler', 'early-childhood'], true))<option value="portfolio">Portfolio</option>@endif
                            </select>
                        </label>
                    @else
                        <label>Replacement document set
                            <select name="set_id" required>
                                @foreach($availableSets as $set)
                                    <option value="{{ $set->id }}">{{ $set->name }} ({{ $set->documentTypes->count() }} documents)</option>
                                @endforeach
                            </select>
                        </label>
                    @endif
                    <label>Due date <input type="date" name="due_date" min="{{ today()->toDateString() }}" value="{{ max(today()->toDateString(), $assignment->due_date->toDateString()) }}" required></label>
                    <button>Confirm replacement</button>
                </form>
            </details>
        @endif
        @if($editable)
            <form method="post" action="{{ route('faculty.assignments.update', [$faculty, $assignment]) }}">
                @csrf
                @method('patch')
                <label>Due date <input type="date" name="due_date" value="{{ $assignment->due_date->toDateString() }}" min="{{ today()->toDateString() }}" required></label>
                <button>Update due date</button>
            </form>
        @else
            <p>Due date: {{ $assignment->due_date->format('M j, Y') }} <span class="hint">(prior cycle; read-only)</span></p>
        @endif
        @if($assignment->documentCase?->referral)
            <p>Download the complete ZIP from the referral after final approval.</p>
        @elseif($assignmentStatus['complete'])
            <a href="{{ route('faculty.assignments.download', [$faculty, $assignment]) }}">Download reviewed set as ZIP</a>
        @else
            <p>ZIP download becomes available after every document is uploaded and reviewed.</p>
        @endif
        <ul>
            @foreach($assignmentStatus['documents'] as $document)
                @php($type = $document['type'])
                <li>
                    <strong>{{ $type->name }}</strong>@if($type->archived_at !== null) <small>(Archived)</small>@endif:
                    @if($type->staff_provided)
                        <span>Provided by Records staff.</span>
                    @endif
                    @if($document['third_party_request'])
                        @include('faculty.third-party-invitations', ['staff' => true])
                    @endif
                    @if($document['missing'])
                        <span>Missing</span>
                    @elseif($document['needs_review'])
                        <span>{{ $document['uploads']->count() }} current file(s); review is pending.</span>
                    @else
                        <span>{{ $document['uploads']->count() }} current file(s); all reviewed.</span>
                    @endif
                    <ul>
                        @foreach($document['uploads'] as $currentUpload)
                            @php($groupKey = $currentUpload->file_group_id ?? 'legacy')
                            <li>
                                <a href="{{ route('faculty.uploads.download', [$faculty, $currentUpload]) }}">{{ $currentUpload->original_name }}</a>
                                — uploaded {{ $currentUpload->uploaded_at->format('M j, Y g:i A') }}
                                @include('faculty.credential-details', ['upload' => $currentUpload])
                                @if($currentUpload->reviewed_at)
                                    — reviewed {{ $currentUpload->reviewed_at->format('M j, Y g:i A') }} by {{ $currentUpload->reviewer?->name ?? 'Records staff' }}
                                @else
                                    — not reviewed
                                    @if(! $type->staff_provided)
                                        <form method="post" action="{{ route('faculty.uploads.review', [$faculty, $currentUpload]) }}" class="inline">
                                            @csrf
                                            <button>Mark reviewed</button>
                                        </form>
                                    @endif
                                @endif
                                <details>
                                    <summary>Version history</summary>
                                    <ul>
                                        @foreach($faculty->uploads->where('document_type_id', $type->id)->filter(fn ($version) => ($version->file_group_id ?? 'legacy') === $groupKey)->sortByDesc('id') as $version)
                                            <li>
                                                <a href="{{ route('faculty.uploads.download', [$faculty, $version]) }}">{{ $version->original_name }}</a>
                                                — uploaded {{ $version->uploaded_at->format('M j, Y g:i A') }}
                                                @include('faculty.credential-details', ['upload' => $version])
                                                @if($version->reviewed_at)
                                                    — reviewed {{ $version->reviewed_at->format('M j, Y g:i A') }}
                                                @else
                                                    — not reviewed
                                                @endif
                                            </li>
                                        @endforeach
                                    </ul>
                                </details>
                            </li>
                        @endforeach
                    </ul>
                    @if($type->staff_provided)
                        @foreach($document['uploads'] as $currentUpload)
                            <form method="post" action="{{ route('faculty.staff-uploads.store', [$faculty, $type]) }}" enctype="multipart/form-data">
                                @csrf
                                <input type="hidden" name="replace_group" value="{{ $currentUpload->file_group_id ?? 'legacy' }}">
                                <label>Replace {{ $currentUpload->original_name }}
                                    <input type="file" name="document" accept=".pdf,.jpg,.jpeg,.png,.doc,.docx" required>
                                </label>
                                <button>Replace file</button>
                            </form>
                        @endforeach
                        <form method="post" action="{{ route('faculty.staff-uploads.store', [$faculty, $type]) }}" enctype="multipart/form-data">
                            @csrf
                            <label>Upload internal file(s), up to 20 files, 20 MB each
                                <input type="file" name="documents[]" accept=".pdf,.jpg,.jpeg,.png,.doc,.docx" multiple required>
                            </label>
                            <button>Upload staff-provided file(s)</button>
                        </form>
                    @endif
                </li>
            @endforeach
        </ul>
        @if($editable && ! $assignment->documentCase?->referral)
            <form method="post" action="{{ route('faculty.assignments.destroy', [$faculty, $assignment]) }}" onsubmit="return confirm('Remove this set assignment? Upload history will be retained.')">
                @csrf
                @method('delete')
                <button>Remove set assignment</button>
            </form>
        @endif
    </section>
@empty
    <p>No document sets assigned.</p>
@endforelse
@if(! $currentCase?->referral && $availableSets->isNotEmpty())
    <details>
        <summary>{{ $currentProgress['has_assignments'] ? 'Add another document set' : 'Assign a document set' }}</summary>
        <form method="post" action="{{ route('faculty.assignments.store', $faculty) }}">
            @csrf
            <label>Document set <select name="set_id" required>
                @foreach($availableSets as $set)
                    <option value="{{ $set->id }}">{{ $set->name }} ({{ $set->documentTypes->count() }} documents)</option>
                @endforeach
            </select></label>
            <label>Due date <input type="date" name="due_date" min="{{ today()->toDateString() }}" required></label>
            <button>Assign document set</button>
        </form>
    </details>
@endif
@php($listedTypeIds = $progress['assignments']->flatMap(fn ($status) => $status['documents']->pluck('type.id'))->unique())
@php($otherUploads = $faculty->uploads->whereNotIn('document_type_id', $listedTypeIds)->sortByDesc('id'))
@if($otherUploads->isNotEmpty())
    <details>
        <summary>Previously submitted files outside the current sets</summary>
        <ul>@foreach($otherUploads as $upload)
            <li>{{ $upload->documentType->name }}: <a href="{{ route('faculty.uploads.download', [$faculty, $upload]) }}">{{ $upload->original_name }}</a> — {{ $upload->uploaded_at->format('M j, Y g:i A') }}
                @include('faculty.credential-details', ['upload' => $upload])
            </li>
        @endforeach</ul>
    </details>
@endif

<h3>Document portal link</h3>
@if($faculty->hasUsableUploadLink())
    <p>Active until {{ $faculty->upload_token_expires_at->format('M j, Y g:i A') }}. The link is private and is not shown here.</p>
    <form method="post" action="{{ route('faculty.upload-link.revoke', $faculty) }}" onsubmit="return confirm('Revoke the current faculty upload link?')">
        @csrf
        @method('delete')
        <button>Revoke link</button>
    </form>
@elseif($faculty->upload_token_hash)
    <p>The existing link is expired or revoked.</p>
@else
    <p>No portal link has been issued.</p>
@endif
<form method="post" action="{{ route('faculty.upload-link.issue', $faculty) }}">
    @csrf
    <label>Link expiration date
        <input type="date" name="expires_at" value="{{ now()->addDays(60)->toDateString() }}" min="{{ today()->toDateString() }}">
    </label>
    <button>{{ $faculty->upload_token_hash ? 'Resend / replace upload link' : 'Issue upload link' }}</button>
</form>
</div>
@endsection
