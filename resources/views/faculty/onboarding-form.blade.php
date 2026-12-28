@php($saved = $onboardingForms->get($document['type']->id)?->data ?? [])
<form method="post" action="{{ route('faculty.portal.onboarding-form', [$token, $document['type']]) }}">
    @csrf
    @if($document['type']->onboarding_key === 'pd-chart')
        <p>Enter your professional development events. Dates may be a year or date range.</p>
        <div data-pd-entries>
            @foreach(old('entries', $saved['entries'] ?? [['date' => '', 'description' => '', 'activity' => '', 'hours' => '']]) as $index => $entry)
                <fieldset><legend>Event</legend>
                    <label>Date or date range <input name="entries[{{ $index }}][date]" value="{{ $entry['date'] ?? '' }}" maxlength="100"></label>
                    <label>Description, title and location <input name="entries[{{ $index }}][description]" value="{{ $entry['description'] ?? '' }}" maxlength="1000"></label>
                    <label>Activity type <input name="entries[{{ $index }}][activity]" value="{{ $entry['activity'] ?? '' }}" maxlength="500" placeholder="Workshop, conference, course, or other"></label>
                    <label>Hours <input name="entries[{{ $index }}][hours]" type="number" step="0.1" min="0" max="10000" value="{{ $entry['hours'] ?? '' }}"></label>
                </fieldset>
            @endforeach
        </div>
        <template data-pd-template>
            <fieldset><legend>Event</legend>
                <label>Date or date range <input name="entries[__INDEX__][date]" maxlength="100"></label>
                <label>Description, title and location <input name="entries[__INDEX__][description]" maxlength="1000"></label>
                <label>Activity type <input name="entries[__INDEX__][activity]" maxlength="500"></label>
                <label>Hours <input name="entries[__INDEX__][hours]" type="number" step="0.1" min="0" max="10000"></label>
            </fieldset>
        </template>
        <button type="button" data-add-pd-entry>Add another event</button>
    @else
        <label>Essay <textarea name="essay" rows="6" maxlength="10000" required>{{ old('essay', $saved['essay'] ?? '') }}</textarea></label>
    @endif
    <button>Save {{ $document['type']->onboarding_key === 'pd-chart' ? 'chart' : 'essay' }}</button>
</form>
