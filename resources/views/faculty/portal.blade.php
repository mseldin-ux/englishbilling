<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Faculty Documents</title>
    <link rel="stylesheet" href="{{ asset('css/billing.css') }}">
</head>
<body>
<main class="faculty-portal">
    <header class="faculty-portal-header">
        <p class="faculty-set-label">Private faculty portal</p>
        <h1>Faculty documents</h1>
        <p>Hello {{ $faculty->first_name }} {{ $faculty->last_name }}. Use this page to submit or replace requested documents.</p>
    </header>
    @unless($editable)<div class="faculty-portal-notice">This onboarding portal is locked. Please contact Records if a correction is needed.</div>@endunless
    @if($corrections->isNotEmpty())
        <section class="faculty-portal-notice faculty-portal-corrections">
        <h2>Corrections requested by Records</h2>
        <ul>@foreach($corrections as $correction)
            <li><strong>{{ $correction->documentType->name }}:</strong> {{ $correction->instructions }}</li>
        @endforeach</ul>
        </section>
    @endif
    @if(session('upload_status'))
        <p class="faculty-portal-notice" role="status">{{ session('upload_status') }}</p>
    @endif
    @if($errors->any())
        <div class="faculty-portal-notice" role="alert">
            <ul>
                @foreach($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif
    @if($progress['has_assignments'] && $progress['faculty_missing_count'] === 0)
        <p class="faculty-portal-notice">All requested faculty-provided documents have been uploaded. Records staff will review them.</p>
    @endif
    @if($progress['staff_missing_count'] > 0)
        <p>Records staff will provide the remaining internal documents.</p>
    @endif
    @forelse($progress['assignments'] as $assignmentStatus)
        <section class="faculty-set faculty-set-current">
            <p class="faculty-set-label">Current document set</p>
            <h2>{{ $assignmentStatus['assignment']->set->name }}</h2>
            @if($assignmentStatus['assignment']->set->description)
                <p>{{ $assignmentStatus['assignment']->set->description }}</p>
            @endif
            <p><strong>Due {{ $assignmentStatus['assignment']->due_date->format('M j, Y') }}</strong></p>
            @foreach($assignmentStatus['documents'] as $document)
                @php($isCredential = $document['type']->onboarding_key === 'montessori-credential')
                <article class="faculty-portal-document">
                    <div class="faculty-portal-document-heading">
                        <h3>{{ $document['type']->name }}</h3>
                        <span class="faculty-portal-badge">
                            @if($document['corrections_pending_count'] > 0) Correction requested
                            @elseif($document['missing']) Needed
                            @elseif($document['uploads']->isEmpty() && ! $document['third_party_request']) Optional
                            @elseif($document['third_party_request'] && $document['third_party_submitted_count'] < $document['third_party_request']->required_count) Awaiting responses
                            @else Received @endif
                        </span>
                    </div>
                    @if($document['optional'])<p>Optional: provide if applicable.</p>@endif
                    @if($document['type']->instructions)
                        <p>{{ $document['type']->instructions }}</p>
                    @endif
                    @if($editable && in_array($document['type']->onboarding_key, ['signed-contract', 'w9'], true))
                        <p><a href="{{ route('faculty.portal.onboarding-download', [$token, $document['type']->onboarding_key === 'w9' ? 'w9' : 'contract']) }}">Download {{ $document['type']->onboarding_key === 'w9' ? 'blank W-9' : 'personalized contract' }}</a></p>
                    @endif
                    @if($document['third_party_request'])
                        @include('faculty.third-party-invitations', ['staff' => false, 'editable' => $editable && in_array($assignmentStatus['assignment']->documentCase?->workflowRun?->status, ['active', 'paused'], true)])
                    @elseif(in_array($document['type']->onboarding_key, ['pd-chart', 'essay-philosophy', 'essay-experience', 'essay-summary'], true))
                        @if($editable)
                        @include('faculty.onboarding-form')
                        @if($document['type']->onboarding_key !== 'pd-chart')
                            @if($document['upload'])<p>Current essay: {{ $document['upload']->original_name }}</p>@endif
                            <form method="post" action="{{ route('faculty.portal.upload', [$token, $document['type']]) }}" enctype="multipart/form-data">
                                @csrf
                                @if($document['upload'])<input type="hidden" name="replace_group" value="{{ $document['upload']->file_group_id ?? 'legacy' }}">@endif
                                <label>Or upload an essay file <input type="file" name="document" accept=".pdf,.jpg,.jpeg,.png,.doc,.docx" required></label>
                                <button>Submit essay file</button>
                            </form>
                        @endif
                        @endif
                    @else
                    @if($document['uploads']->isNotEmpty())
                        <p>Current files ({{ $document['uploads']->count() }}):</p>
                        <ul class="faculty-portal-files">
                            @foreach($document['uploads'] as $currentUpload)
                                <li>
                                    {{ $currentUpload->original_name }} — received {{ $currentUpload->uploaded_at->format('M j, Y g:i A') }}
                                    @if($isCredential)@include('faculty.credential-details', ['upload' => $currentUpload])@endif
                                    @if($editable)<details @if(old('credential_form') === 'credential-'.$currentUpload->id) open @endif>
                                        <summary>Replace this file</summary>
                                        <form method="post" action="{{ route('faculty.portal.upload', ['token' => $token, 'type' => $document['type']->id]) }}" enctype="multipart/form-data">
                                        @csrf
                                        <input type="hidden" name="replace_group" value="{{ $currentUpload->file_group_id ?? 'legacy' }}">
                                        @if($isCredential)@include('faculty.credential-fields', ['formId' => 'credential-'.$currentUpload->id, 'credentialUpload' => $currentUpload])@endif
                                        <label>Replace this file
                                            <input type="file" name="document" accept=".pdf,.jpg,.jpeg,.png,.doc,.docx" required>
                                        </label>
                                        <button>Replace file</button>
                                    </form></details>@endif
                                </li>
                            @endforeach
                        </ul>
                    @else
                        <p>This document has not been received.</p>
                    @endif
                    @if($editable)<form method="post" action="{{ route('faculty.portal.upload', ['token' => $token, 'type' => $document['type']->id]) }}" enctype="multipart/form-data">
                        @csrf
                        @if($isCredential)
                        <p>Upload each credential separately with its own details.</p>
                        @include('faculty.credential-fields', ['formId' => 'credential-new-'.$document['type']->id, 'credentialUpload' => null])
                        <label>Add a credential file (up to 20 MB)
                            <input type="file" name="document" accept=".pdf,.jpg,.jpeg,.png,.doc,.docx" required>
                        </label>
                        <button>Add credential</button>
                        @else
                        <label>Add file(s) (up to 20 files, 20 MB each)
                            <input type="file" name="documents[]" accept=".pdf,.jpg,.jpeg,.png,.doc,.docx" multiple required>
                        </label>
                        <button>Add file(s)</button>
                        @endif
                    </form>@endif
                    @endif
                </article>
            @endforeach
        </section>
    @empty
        <p>No faculty-provided documents are currently requested. Please contact the Records office if you believe this is an error.</p>
    @endforelse
    <p>If you have questions, please contact the Records office.</p>
</main>
<script>
document.querySelectorAll('[data-add-pd-entry]').forEach((button) => {
    button.addEventListener('click', () => {
        const form = button.closest('form');
        const entries = form.querySelector('[data-pd-entries]');
        const index = entries.querySelectorAll('fieldset').length;
        if (index >= 100) return;
        const html = form.querySelector('[data-pd-template]').innerHTML.replaceAll('__INDEX__', index);
        entries.insertAdjacentHTML('beforeend', html);
    });
});
</script>
</body>
</html>
