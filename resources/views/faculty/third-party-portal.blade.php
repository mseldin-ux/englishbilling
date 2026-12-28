<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Faculty document request</title>
    <link rel="stylesheet" href="{{ asset('css/billing.css') }}">
</head>
<body>
<main class="faculty-portal faculty-recommender">
    <header class="faculty-portal-header">
        <p class="faculty-set-label">Private faculty document request</p>
        <h1>{{ $thirdPartyRequest->documentType->name }}</h1>
        <p>For <strong>{{ $thirdPartyRequest->documentCase->faculty->displayName() }}</strong></p>
        @if(in_array($thirdPartyRequest->method, ['recommendation', 'letter'], true))
            <p>Faculty position: {{ $thirdPartyRequest->position }}</p>
        @endif
    </header>

    @if($corrections->isNotEmpty())
        <section class="faculty-portal-notice faculty-portal-corrections">
            <h2>Corrections requested by Records</h2>
            <ul>@foreach($corrections as $correction)<li>{{ $correction->instructions }}</li>@endforeach</ul>
        </section>
    @endif
    @if(session('draft_saved'))
        <p class="faculty-portal-notice" role="status">Your draft was saved. It has not been submitted.</p>
    @endif
    @if($errors->any())
        <div class="faculty-portal-notice" role="alert">
            <strong>Please review the following:</strong>
            <ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        </div>
    @endif
    @if($thirdPartyRequest->documentType->onboarding_key === null && $thirdPartyRequest->documentType->instructions)
        <div class="faculty-portal-notice">{{ $thirdPartyRequest->documentType->instructions }}</div>
    @endif

    @if(in_array($thirdPartyRequest->method, ['recommendation', 'letter'], true) && $invitation->submitted_at && ! $invitation->reopened)
        <div class="faculty-portal-notice" role="status">Your response has been submitted. Please contact Records if it needs to be changed.</div>
    @elseif(in_array($thirdPartyRequest->method, ['recommendation', 'letter'], true))
        @php($draft = $invitation->draft_data ?? [])
        <form method="post" action="{{ route('faculty.third-party.submit', $token) }}" enctype="multipart/form-data">
            @csrf
            <section class="faculty-set faculty-set-current">
                <p class="faculty-set-label">Your information</p>
                <div class="faculty-recommender-identity">
                    <label>Your name
                        <input name="name" value="{{ old('name', $draft['name'] ?? $invitation->name) }}" maxlength="255" required>
                    </label>
                    <label>Your title and organization{{ $thirdPartyRequest->method === 'letter' ? ' (optional)' : '' }}
                        <input name="organization" value="{{ old('organization', $draft['organization'] ?? '') }}" maxlength="255" @required($thirdPartyRequest->method === 'recommendation')>
                    </label>
                </div>
                @if($thirdPartyRequest->method === 'recommendation')
                    <label>In what professional capacity do you know the candidate, and for how long?
                        <textarea name="relationship" rows="4" maxlength="10000" required>{{ old('relationship', $draft['relationship'] ?? '') }}</textarea>
                    </label>
                @endif
            </section>

            @if($thirdPartyRequest->method === 'recommendation')
                <section class="faculty-set">
                    <h2>Areas of experience</h2>
                    <p>Select an option for each area. Comments are optional when you can comment.</p>
                    @foreach($areas as $key => $label)
                        <fieldset class="faculty-recommender-area">
                            <legend>{{ $label }}</legend>
                            <div class="faculty-recommender-choices">
                                <label><input type="radio" name="areas[{{ $key }}][choice]" value="can_comment" @checked(old("areas.$key.choice", data_get($draft, "areas.$key.choice")) === 'can_comment') required> Can comment</label>
                                <label><input type="radio" name="areas[{{ $key }}][choice]" value="no_comment" @checked(old("areas.$key.choice", data_get($draft, "areas.$key.choice")) === 'no_comment')> No comment</label>
                            </div>
                            <label>Comments (optional; only if you can comment)
                                <textarea name="areas[{{ $key }}][comment]" rows="3" maxlength="5000">{{ old("areas.$key.comment", data_get($draft, "areas.$key.comment")) }}</textarea>
                            </label>
                        </fieldset>
                    @endforeach
                    <label>Additional comments <textarea name="additional_comments" rows="4" maxlength="10000">{{ old('additional_comments', $draft['additional_comments'] ?? '') }}</textarea></label>
                </section>
            @else
                <section class="faculty-set">
                    <h2>Letter of support</h2>
                    <label>Letter of support <textarea name="response" rows="8" maxlength="10000" required>{{ old('response', $draft['response'] ?? '') }}</textarea></label>
                </section>
            @endif

            <section class="faculty-set">
                <h2>Supporting documents</h2>
                <label>Supporting documents (optional, up to 20 files, 20 MB each)
                    <input type="file" name="attachments[]" accept=".pdf,.jpg,.jpeg,.png,.doc,.docx" multiple>
                </label>
                <p>Supporting documents are sent only with your final submission; they are not saved with drafts.</p>
            </section>
            <section class="faculty-set">
                <h2>Sign and submit</h2>
                <label>Typed signature <input name="signature" value="{{ old('signature', $draft['signature'] ?? '') }}" maxlength="255" required></label>
                <label class="faculty-recommender-confirm"><input type="checkbox" name="confirm" value="1" required> I confirm this is my response and my typed name is my signature.</label>
                <div class="faculty-recommender-actions">
                    <button>Submit final response</button>
                    <button type="submit" formaction="{{ route('faculty.third-party.draft', $token) }}" formnovalidate>Save draft</button>
                </div>
            </section>
        </form>
    @else
        <section class="faculty-set faculty-set-current">
            @if($invitation->submitted_at && ! $invitation->reopened)
                <p>Your response has been submitted. You may replace the file while the request remains open.</p>
            @endif
            @if($thirdPartyRequest->form_url)<p><a href="{{ $thirdPartyRequest->form_url }}" rel="noreferrer">Open the requested form</a></p>@endif
            @if($thirdPartyRequest->pdf_path)<p>The requested PDF form is attached to your invitation email.</p>@endif
            <form method="post" action="{{ route('faculty.third-party.submit', $token) }}" enctype="multipart/form-data">
                @csrf
                <label>Response file (up to 20 MB) <input type="file" name="document" accept=".pdf,.jpg,.jpeg,.png,.doc,.docx" required></label>
                <button>{{ $invitation->submitted_at ? 'Replace response file' : 'Submit response' }}</button>
            </form>
        </section>
    @endif
    <p>Please contact Records if you need help or need to change a submitted form.</p>
</main>
</body>
</html>
