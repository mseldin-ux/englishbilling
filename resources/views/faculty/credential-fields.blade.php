@php
    $formValues = old('credential_form') === $formId;
    $level = $formValues ? old('credential_level') : ($credentialUpload?->credential_level);
    $affiliation = $formValues ? old('credential_affiliation') : ($credentialUpload?->credential_affiliation);
    $program = $formValues ? old('credential_program') : ($credentialUpload?->credential_program);
@endphp
<input type="hidden" name="credential_form" value="{{ $formId }}">
<div class="faculty-credential-fields">
    <label for="{{ $formId }}-level">Credential level
        <select id="{{ $formId }}-level" name="credential_level" required>
            <option value="">Choose a level</option>
            @foreach(\App\Models\FacultyDocumentUpload::CREDENTIAL_LEVELS as $option)
                <option value="{{ $option }}" @selected($level === $option)>{{ $option }}</option>
            @endforeach
        </select>
    </label>
    <label for="{{ $formId }}-affiliation">Affiliation
        <select id="{{ $formId }}-affiliation" name="credential_affiliation" required>
            <option value="">Choose an affiliation</option>
            @foreach(\App\Models\FacultyDocumentUpload::CREDENTIAL_AFFILIATIONS as $option)
                <option value="{{ $option }}" @selected($affiliation === $option)>{{ $option }}</option>
            @endforeach
        </select>
    </label>
    <label for="{{ $formId }}-program">Program name
        <input id="{{ $formId }}-program" type="text" name="credential_program" maxlength="128" value="{{ $program }}" required>
    </label>
</div>
