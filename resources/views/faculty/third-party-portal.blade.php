<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Faculty document request</title></head>
<body>
<main>
    <h1>{{ $thirdPartyRequest->documentType->name }}</h1>
    <p>For {{ $thirdPartyRequest->documentCase->faculty->displayName() }}</p>
    @if($thirdPartyRequest->documentType->instructions)<p>{{ $thirdPartyRequest->documentType->instructions }}</p>@endif
    @if($errors->any())<div role="alert"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    @if($thirdPartyRequest->method === 'recommendation' && $invitation->submitted_at && ! $invitation->reopened)
        <p>Your response has been submitted. Please contact Records if it needs to be changed.</p>
    @elseif($thirdPartyRequest->method === 'recommendation')
        <form method="post" action="{{ route('faculty.third-party.submit', $token) }}">
            @csrf
            <p>Faculty position: {{ $thirdPartyRequest->position }}</p>
            <label>Your name <input name="name" value="{{ old('name', $invitation->name) }}" maxlength="255" required></label>
            <label>Your title and organization <input name="organization" value="{{ old('organization') }}" maxlength="255" required></label>
            <label>In what professional capacity do you know the candidate, and for how long?
                <textarea name="relationship" maxlength="10000" required>{{ old('relationship') }}</textarea>
            </label>
            @foreach($areas as $key => $label)
                <fieldset>
                    <legend>{{ $label }}</legend>
                    <label><input type="radio" name="areas[{{ $key }}][choice]" value="can_comment" @checked(old("areas.$key.choice") === 'can_comment') required> Can comment</label>
                    <label><input type="radio" name="areas[{{ $key }}][choice]" value="no_comment" @checked(old("areas.$key.choice") === 'no_comment')> No comment</label>
                    <label>Comments (optional; only if you can comment) <textarea name="areas[{{ $key }}][comment]" maxlength="5000">{{ old("areas.$key.comment") }}</textarea></label>
                </fieldset>
            @endforeach
            <label>Additional comments <textarea name="additional_comments" maxlength="10000">{{ old('additional_comments') }}</textarea></label>
            <label>Typed signature <input name="signature" value="{{ old('signature') }}" maxlength="255" required></label>
            <label><input type="checkbox" name="confirm" value="1" required> I confirm this is my response and my typed name is my signature.</label>
            <button>Submit final response</button>
        </form>
    @else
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
    @endif
    <p>Please contact Records if you need help or need to change a submitted form.</p>
</main>
</body>
</html>
