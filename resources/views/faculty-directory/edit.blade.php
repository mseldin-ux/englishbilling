@extends('layouts.app')
@section('content')
<p><a href="{{ route('faculty-directory.index') }}">Faculty Directory</a></p>
<h2>{{ $person->exists ? $person->name : 'Add faculty' }}</h2>
<form method="post" action="{{ $person->exists ? route('faculty-directory.update', $person) : route('faculty-directory.store') }}">
    @csrf
    @if($person->exists) @method('put') <input type="hidden" name="version" value="{{ $person->version }}"> @endif
    <section class="faculty-set faculty-set-current">
        <h3>Faculty information</h3>
        <div class="faculty-directory-grid">
            <label>Name <input name="name" value="{{ old('name', $person->name) }}" maxlength="255" required></label>
            <label>Status <select name="status"><option value="">Not specified</option>
                @foreach(['active' => 'Active', 'inactive' => 'Inactive'] as $value => $label)<option value="{{ $value }}" @selected(old('status', $person->status) === $value)>{{ $label }}</option>@endforeach
            </select></label>
            <label>Position <input name="position" value="{{ old('position', $person->position) }}" maxlength="255"></label>
            <label>College degree <select name="has_degree"><option value="">Not specified</option>
                <option value="1" @selected((string) old('has_degree', $person->has_degree) === '1')>Yes</option>
                <option value="0" @selected((string) old('has_degree', $person->has_degree === false ? '0' : $person->has_degree) === '0')>No</option>
            </select></label>
            <label>Onboarding level <input name="onboarding_level" value="{{ old('onboarding_level', $person->onboarding_level) }}" maxlength="32"></label>
            <label>Onboarding pathway <input name="onboarding_pathway" value="{{ old('onboarding_pathway', $person->onboarding_pathway) }}" maxlength="32"></label>
            <label>Onboarding approval date <input type="datetime-local" name="onboarding_approved_at" value="{{ old('onboarding_approved_at', $person->onboarding_approved_at?->format('Y-m-d\TH:i')) }}"></label>
        </div>
        <label>Original chart name and role <textarea name="source_name_and_role" rows="2" maxlength="10000">{{ old('source_name_and_role', $person->source_name_and_role) }}</textarea></label>
    </section>
    <section class="faculty-set">
        <h3>Contact information</h3>
        <div class="faculty-directory-grid">
            @foreach(['personal_email' => 'Personal email', 'cgms_email' => 'CGMS email', 'phone' => 'Phone', 'address' => 'Address',
                'city' => 'City', 'state' => 'State / province', 'postal_code' => 'ZIP / postal code', 'country' => 'Country'] as $field => $label)
                <label>{{ $label }} <input name="{{ $field }}" value="{{ old($field, $person->$field) }}"></label>
            @endforeach
        </div>
        <label>Other contact information <textarea name="other_contact" rows="2" maxlength="4000">{{ old('other_contact', $person->other_contact) }}</textarea></label>
    </section>
    <section class="faculty-set">
        <h3>Programs currently working in</h3>
        <div class="faculty-directory-choices">
            @foreach(\App\Models\FacultyDirectory::PROGRAMS as $key => $label)
                <label><input type="checkbox" name="programs[]" value="{{ $key }}" @checked(in_array($key, old('programs', $person->exists ? array_keys(array_filter(\App\Models\FacultyDirectory::PROGRAMS, fn ($label, $key) => $person->{'program_'.$key}, ARRAY_FILTER_USE_BOTH)) : []), true))> {{ $label }}</label>
            @endforeach
        </div>
        <h3>Roles</h3>
        <div class="faculty-directory-choices">
            @foreach(\App\Models\FacultyDirectory::ROLES as $key => $label)
                <label><input type="checkbox" name="roles[]" value="{{ $key }}" @checked(in_array($key, old('roles', $person->exists ? array_keys(array_filter(\App\Models\FacultyDirectory::ROLES, fn ($label, $key) => $person->{'role_'.$key}, ARRAY_FILTER_USE_BOTH)) : []), true))> {{ $label }}</label>
            @endforeach
        </div>
    </section>
    <section class="faculty-set">
        <h3>Onboarding essays</h3>
        @foreach(['essay_philosophy' => 'Educational philosophy', 'essay_experience' => 'Professional experience and skills', 'essay_summary' => 'Summary'] as $field => $label)
            <label>{{ $label }} <textarea name="{{ $field }}" rows="3" maxlength="10000">{{ old($field, $person->$field) }}</textarea></label>
        @endforeach
    </section>
    @unless($person->exists)<label><input type="checkbox" name="confirm_duplicate" value="1"> Create a separate entry even if a possible match exists.</label>@endunless
    <button>Save faculty information</button>
</form>

@if($person->exists)
    <section class="faculty-set">
        <h3>Degrees, credentials, experience and professional development</h3>
        <p>Dates may be a year, year-month, or full date. Source dates preserve the original spreadsheet text.</p>
        @foreach($person->details as $detail)
            <details class="faculty-directory-detail">
                <summary>{{ \App\Models\FacultyDirectoryDetail::KINDS[$detail->kind] ?? $detail->kind }} — {{ $detail->name ?: 'Unnamed' }}</summary>
                <form method="post" action="{{ route('faculty-directory.details.update', [$person, $detail]) }}">
                    @csrf @method('put') <input type="hidden" name="version" value="{{ $person->version }}">
                    @include('faculty-directory.detail-fields', ['detail' => $detail])
                    <button>Save detail</button>
                </form>
                <form method="post" action="{{ route('faculty-directory.details.destroy', [$person, $detail]) }}" onsubmit="return confirm('Delete this detail?')">
                    @csrf @method('delete') <input type="hidden" name="version" value="{{ $person->version }}"><button>Delete detail</button>
                </form>
            </details>
        @endforeach
        <details><summary>Add a detail</summary>
            <form method="post" action="{{ route('faculty-directory.details.store', $person) }}">
                @csrf <input type="hidden" name="version" value="{{ $person->version }}">
                @include('faculty-directory.detail-fields', ['detail' => new \App\Models\FacultyDirectoryDetail])
                <button>Add detail</button>
            </form>
        </details>
        @if($deletedDetails->isNotEmpty())
            <details><summary>Deleted details</summary>
                @foreach($deletedDetails as $detail)
                    <form method="post" action="{{ route('faculty-directory.details.restore', [$person, $detail->id]) }}">
                        @csrf <input type="hidden" name="version" value="{{ $person->version }}">
                        {{ \App\Models\FacultyDirectoryDetail::KINDS[$detail->kind] ?? $detail->kind }} — {{ $detail->name ?: 'Unnamed' }}
                        <button>Restore</button>
                    </form>
                @endforeach
            </details>
        @endif
    </section>
    @if($person->sources->whereNotNull('payload')->isNotEmpty())
        <section class="faculty-set"><h3>Reviewed source information</h3>
            <ul>@foreach($person->sources->whereNotNull('payload') as $source)
                <li><a href="{{ route('faculty-directory.review', $source) }}">{{ $source->source_label }}</a></li>
            @endforeach</ul>
        </section>
    @endif
    <form method="post" action="{{ route('faculty-directory.destroy', $person) }}" onsubmit="return confirm('Delete this entry? It can be restored.')">
        @csrf @method('delete') <input type="hidden" name="version" value="{{ $person->version }}"><button>Delete entry</button>
    </form>
@endif
@endsection
