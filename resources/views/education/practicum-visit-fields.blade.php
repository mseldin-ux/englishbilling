<div class="field-grid">
    @foreach(\App\Models\StudentPracticumVisit::FIELDS as $name => $label)
        @php
            $raw = $visit?->getRawOriginal($name);
            $oldKey = 'visit.'.$visitKey.'.'.$name;
            $value = old($oldKey, in_array($name, \App\Models\StudentPracticumVisit::BOOLEAN_FIELDS, true)
                ? ($raw === null ? '' : ((bool) $raw ? '1' : '0'))
                : ($raw ?? ''));
            $wide = in_array($name, \App\Models\StudentPracticumVisit::DATE_FIELDS, true) === false
                && ! in_array($name, ['assigned_field_consultant', 'visit_format'], true)
                && ! in_array($name, \App\Models\StudentPracticumVisit::BOOLEAN_FIELDS, true);
        @endphp
        <div class="field-row {{ $wide ? 'wide-field' : '' }}">
            <label for="visit-{{ $formId }}-{{ $name }}">{{ $label }}</label>
            @if(in_array($name, \App\Models\StudentPracticumVisit::DATE_FIELDS, true))
                <input id="visit-{{ $formId }}-{{ $name }}" type="date" name="visit[{{ $visitKey }}][{{ $name }}]"
                    value="{{ $value }}" @required($isNew)>
            @elseif($name === 'visit_format')
                <select id="visit-{{ $formId }}-{{ $name }}" name="visit[{{ $visitKey }}][{{ $name }}]" @required($isNew)>
                    <option value="">Not specified</option>
                    @foreach(\App\Models\StudentPracticumVisit::FORMATS as $format)
                        <option value="{{ $format }}" @selected($value === $format)>{{ $format }}</option>
                    @endforeach
                </select>
            @elseif(in_array($name, \App\Models\StudentPracticumVisit::BOOLEAN_FIELDS, true))
                <select id="visit-{{ $formId }}-{{ $name }}" name="visit[{{ $visitKey }}][{{ $name }}]" @required($isNew)>
                    <option value="">Not specified</option>
                    <option value="1" @selected($value === '1')>Yes</option>
                    <option value="0" @selected($value === '0')>No</option>
                </select>
            @else
                <input id="visit-{{ $formId }}-{{ $name }}" type="text" name="visit[{{ $visitKey }}][{{ $name }}]"
                    value="{{ $value }}" maxlength="255" @required($isNew)>
            @endif
        </div>
    @endforeach
</div>
