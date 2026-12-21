<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Faculty Documents</title>
</head>
<body>
<main>
    <h1>Faculty Document Uploads</h1>
    <p>Hello {{ $faculty->first_name }} {{ $faculty->last_name }}. Use this private page to submit or replace requested documents.</p>
    @if(session('upload_status'))
        <p role="status">{{ session('upload_status') }}</p>
    @endif
    @if($errors->any())
        <div role="alert">
            <ul>
                @foreach($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif
    @if($progress['has_assignments'] && $progress['faculty_missing_count'] === 0)
        <p>All requested faculty-provided documents have been uploaded. Records staff will review them.</p>
    @endif
    @if($progress['staff_missing_count'] > 0)
        <p>Records staff will provide the remaining internal documents.</p>
    @endif
    @forelse($progress['assignments'] as $assignmentStatus)
        <section>
            <h2>{{ $assignmentStatus['assignment']->set->name }}</h2>
            @if($assignmentStatus['assignment']->set->description)
                <p>{{ $assignmentStatus['assignment']->set->description }}</p>
            @endif
            <p>Due {{ $assignmentStatus['assignment']->due_date->format('M j, Y') }}</p>
            @foreach($assignmentStatus['documents'] as $document)
                <article>
                    <h3>{{ $document['type']->name }}</h3>
                    @if($document['type']->instructions)
                        <p>{{ $document['type']->instructions }}</p>
                    @endif
                    @if($document['third_party_request'])
                        @include('faculty.third-party-invitations', ['staff' => false, 'editable' => in_array($assignmentStatus['assignment']->documentCase?->workflowRun?->status, ['active', 'paused'], true)])
                    @else
                    @if($document['uploads']->isNotEmpty())
                        <p>Current files ({{ $document['uploads']->count() }}):</p>
                        <ul>
                            @foreach($document['uploads'] as $currentUpload)
                                <li>
                                    {{ $currentUpload->original_name }} — received {{ $currentUpload->uploaded_at->format('M j, Y g:i A') }}
                                    <form method="post" action="{{ route('faculty.portal.upload', ['token' => $token, 'type' => $document['type']->id]) }}" enctype="multipart/form-data">
                                        @csrf
                                        <input type="hidden" name="replace_group" value="{{ $currentUpload->file_group_id ?? 'legacy' }}">
                                        <label>Replace this file
                                            <input type="file" name="document" accept=".pdf,.jpg,.jpeg,.png,.doc,.docx" required>
                                        </label>
                                        <button>Replace file</button>
                                    </form>
                                </li>
                            @endforeach
                        </ul>
                    @else
                        <p>This document has not been received.</p>
                    @endif
                    <form method="post" action="{{ route('faculty.portal.upload', ['token' => $token, 'type' => $document['type']->id]) }}" enctype="multipart/form-data">
                        @csrf
                        <label>Add file(s) (up to 20 files, 20 MB each)
                            <input type="file" name="documents[]" accept=".pdf,.jpg,.jpeg,.png,.doc,.docx" multiple required>
                        </label>
                        <button>Add file(s)</button>
                    </form>
                    @endif
                </article>
            @endforeach
        </section>
    @empty
        <p>No faculty-provided documents are currently requested. Please contact the Records office if you believe this is an error.</p>
    @endforelse
    <p>If you have questions, please contact the Records office.</p>
</main>
</body>
</html>
