@extends('layouts.app')
@section('content')
<script src="{{ asset('js/records.js') }}?v={{ hash_file('sha256', public_path('js/records.js')) }}" defer></script>
@if(!$student->exists)<script src="{{ asset('js/sponsor-practicum.js') }}" defer></script>@endif
<h2>{{ $student->exists ? 'Edit student records fields' : 'Create student' }}</h2>
<p>User ID: <strong>{{ $student->exists ? $student->id : 'Assigned when created' }}</strong></p>
@if($student->exists && $student->stageSummary())<p>Current stage (read only): {{ $student->stageSummary() }}</p>@endif
<p><a href="{{ route('workspace.index') }}">Back to table</a></p>
@if($student->exists)
<div id="student-detail" data-lock-status="{{ route('workspace.status', $student) }}"
    data-lock-release="{{ route('workspace.release', $student) }}" data-lock-token="{{ $editLock['token'] }}"
    data-lock-owned="{{ $editLock['owned'] ? '1' : '0' }}">
<p id="edit-lock-message">{{ $editLock['owned'] ? 'Editing lock held by you.' : 'Read only — locked by '.$editLock['editor'] }}</p>
@endif
<form data-records-form @if($student->exists) data-confirm-grad-date @endif method="post" action="{{ $student->exists ? route('workspace.update', $student) : route('workspace.store') }}">
    @csrf
    @if($student->exists)
        @method('PATCH')
        <input type="hidden" name="version" value="{{ \App\Billing\RecordVersion::of($student) }}">
        <input type="hidden" name="_edit_lock" value="{{ $editLock['token'] }}">
    @endif
    <div class="records-edit-actions">
        @if($student->exists)<button id="done-editing" type="button" @disabled(!$editLock['owned'])>Done Editing</button>@endif
        <div>
            <label for="student-field-hasenrolled">Has enrolled</label>
            <span class="field-help" tabindex="0" role="img" aria-label="About Has enrolled" aria-describedby="field-help-hasenrolled">ⓘ<span class="field-tooltip" id="field-help-hasenrolled" role="tooltip">{{ \App\Billing\StudentFields::CHECKBOX_HELP['hasenrolled'] }}</span></span>
            <input type="hidden" name="hasenrolled" value="0">
            <input type="checkbox" name="hasenrolled" value="1" id="student-field-hasenrolled" aria-describedby="field-help-hasenrolled" @checked(old('hasenrolled', $student->hasenrolled))>
        </div>
    </div>
    <div class="student-columns">
        @foreach([array_slice($groups, 0, 2, true), array_slice($groups, 2, null, true)] as $column)
            <div>@foreach($column as $heading => $fields)
                @include('students.fieldset', ['fields' => array_diff_key($fields, ['hasenrolled' => true]),
                    'recordsCheckboxes' => true, 'recordsNamesRow' => $heading === 'Learner and contact information'])
            @endforeach</div>
        @endforeach
    </div>
    <button @disabled($student->exists && !$editLock['owned'])>Save</button>
</form>
@if($student->exists)@include('students.history')@endif
@if($student->exists)</div>@endif
@endsection
