@extends('layouts.app')
@section('content')
<script src="{{ asset('js/education.js') }}" defer></script>
<div id="student-detail" data-lock-status="{{ route('education.lock.status', $student) }}"
    data-lock-release="{{ route('education.lock.release', $student) }}" data-lock-token="{{ $editLock['token'] }}"
    data-lock-owned="{{ $editLock['owned'] ? '1' : '0' }}">
    <p id="edit-lock-message">{{ $editLock['owned'] ? 'Editing lock held by you.' : 'Read only — locked by '.$editLock['editor'] }}</p>
    <button id="done-editing" type="button" @disabled(!$editLock['owned'])>Done Editing</button>
    <p><a href="{{ route('education.index') }}">Back to Student Records</a></p>
    <h2>{{ $student->displayName() ?: 'Unnamed Learner' }} — Record {{ $student->id }}</h2>
    @if(auth()->user()->canUseEducationWorkspace())
        <p>Profile, enrollment, and support team information is read-only. You may edit practicum information and visits.</p>
    @endif
    <section id="practicum-visits">
        <h3>Practicum Visits</h3>
        <p>Completed visits: <strong>{{ $completedVisitCount }}</strong> (at least 3 expected).
            In progress: <strong>{{ $inProgressVisitCount }}</strong>.</p>
        @foreach($visits as $visit)
            <details>
                <summary>Visit {{ $loop->iteration }} — {{ $visit->isComplete() ? 'Completed' : 'In progress' }}</summary>
                <p>Saving changes to an existing visit requires confirmation.</p>
                <form method="post" action="{{ route('education.practicum-visits.update', [$student, $visit]) }}"
                    data-existing-practicum-visit>
                    @csrf
                    @method('PATCH')
                    <input type="hidden" name="version" value="{{ \App\Billing\RecordVersion::of($visit) }}">
                    <input type="hidden" name="confirmed" value="0">
                    @include('education.practicum-visit-fields', [
                        'visit' => $visit, 'visitKey' => (string) $visit->id,
                        'formId' => 'existing-'.$visit->id, 'isNew' => false,
                    ])
                    <button type="submit">Save Existing Visit</button>
                </form>
            </details>
        @endforeach
        <details>
            <summary>Add Practicum Visit</summary>
            <p>All visit fields are required to create a new entry.</p>
            <form method="post" action="{{ route('education.practicum-visits.store', $student) }}" data-new-practicum-visit>
                @csrf
                @include('education.practicum-visit-fields', [
                    'visit' => null, 'visitKey' => 'new', 'formId' => 'new', 'isNew' => true,
                ])
                <button type="submit">Create Practicum Visit</button>
            </form>
        </details>
    </section>
    <form method="post" action="{{ route('education.update', $student) }}" data-education-form>
        @csrf
        @method('PATCH')
        <input type="hidden" name="version" value="{{ \App\Billing\RecordVersion::of($student) }}">
        <input type="hidden" name="_edit_lock" value="{{ $editLock['token'] }}">
        @foreach($groups as $heading => $fields)
            <fieldset @disabled(auth()->user()->canUseEducationWorkspace() && $heading !== \App\Billing\EducationFields::PRACTICUM_GROUP)>
                <legend>{{ $heading }}</legend>
                <div class="field-grid">
                    @foreach($fields as $name => $field)
                        @php
                            $raw = match ($field['source']) {
                                'student' => $student->getRawOriginal($name),
                                'education' => $student->educationFields?->getRawOriginal($name),
                                default => null,
                            };
                            $formatted = in_array($field['type'], ['date'], true) && $raw
                                ? substr((string) $raw, 0, 10) : $raw;
                            $value = old($name, $formatted ?? '');
                            $wide = in_array($field['type'], ['textarea', 'repeater'], true);
                        @endphp
                        <div class="field-row {{ $wide ? 'wide-field' : '' }}" @if($name === 'practicum_type_other') data-other-practicum @endif>
                            <label for="education-field-{{ $name }}">{{ $field['label'] }}</label>
                            @if($field['type'] === 'flag')
                                <span>
                                    @if($student->flag > 0)
                                        <span role="img" aria-label="Account flagged" title="Account flagged">&#9873;</span> Flagged
                                    @else
                                        Not flagged
                                    @endif
                                    <span class="hint">(read only)</span>
                                </span>
                            @elseif($field['type'] === 'primary_key')
                                <span>{{ $student->id }}</span>
                            @elseif($field['type'] === 'repeater')
                                <input type="hidden" name="age_counts_present" value="1">
                                <div id="age-counts" data-next-index="{{ count($ageCounts) }}">
                                    <table>
                                        <thead><tr><th>Age</th><th>Number of Children</th><th>Actions</th></tr></thead>
                                        <tbody id="age-count-rows">
                                            @foreach($ageCounts as $index => $row)
                                                <tr data-age-count-row>
                                                    <td><input aria-label="Age" name="age_counts[{{ $index }}][age]" value="{{ $row['age'] ?? '' }}" maxlength="64" required></td>
                                                    <td><input aria-label="Number of children" type="number" min="0" max="65535" step="1" name="age_counts[{{ $index }}][children_count]" value="{{ $row['children_count'] ?? '' }}" required></td>
                                                    <td><button type="button" data-remove-age-count>Remove</button></td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                    <button type="button" id="add-age-count">Add age row</button>
                                    <template id="age-count-row-template">
                                        <tr data-age-count-row>
                                            <td><input aria-label="Age" name="age_counts[__INDEX__][age]" maxlength="64" required></td>
                                            <td><input aria-label="Number of children" type="number" min="0" max="65535" step="1" name="age_counts[__INDEX__][children_count]" required></td>
                                            <td><button type="button" data-remove-age-count>Remove</button></td>
                                        </tr>
                                    </template>
                                </div>
                            @elseif($field['type'] === 'checkbox')
                                <input type="hidden" name="{{ $name }}" value="0">
                                <input type="checkbox" name="{{ $name }}" value="1" id="education-field-{{ $name }}" @checked((bool) $value)>
                            @elseif($field['type'] === 'textarea')
                                <textarea name="{{ $name }}" id="education-field-{{ $name }}" rows="4">{{ $value }}</textarea>
                            @elseif($field['type'] === 'program')
                                <select name="{{ $name }}" id="education-field-{{ $name }}">
                                    <option value="">No program</option>
                                    @foreach($programs as $program)
                                        <option value="{{ $program->id }}" @selected((string) $value === (string) $program->id)>
                                            {{ $program->program }}{{ $program->staged ? ' (staged)' : '' }}
                                        </option>
                                    @endforeach
                                </select>
                            @elseif($field['type'] === 'choice')
                                <select name="{{ $name }}" id="education-field-{{ $name }}">
                                    <option value="">Not specified</option>
                                    @foreach($field['options'] as $option)
                                        <option value="{{ $option }}" @selected($value === $option)>{{ $option }}</option>
                                    @endforeach
                                </select>
                            @elseif($field['type'] === 'timezone')
                                <select name="{{ $name }}" id="education-field-{{ $name }}">
                                    <option value="">Not specified</option>
                                    @foreach(\DateTimeZone::listIdentifiers() as $timezone)
                                        <option value="{{ $timezone }}" @selected($value === $timezone)>{{ $timezone }}</option>
                                    @endforeach
                                </select>
                            @else
                                <input name="{{ $name }}" id="education-field-{{ $name }}"
                                    type="{{ $field['type'] === 'date' ? 'date' : 'text' }}" value="{{ $value }}"
                                    @if(isset($field['max'])) maxlength="{{ $field['max'] }}" @endif>
                            @endif
                        </div>
                    @endforeach
                </div>
            </fieldset>
        @endforeach
        <button type="submit">Save Education Record</button>
        <span class="form-status" role="status"></span>
    </form>
</div>
@endsection
