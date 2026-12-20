<fieldset @if($heading === 'Practicum Internship Info' && !$student->exists) data-practicum-fields @endif><legend>{{ $heading }}</legend>
    @if($heading === 'Practicum Internship Info' && !$student->exists)
        <label><input type="checkbox" name="sponsor_same_as_practicum" value="1" data-sponsor-same @checked(old('sponsor_same_as_practicum'))> Sponsor information is the same as the practicum site</label>
        <p class="hint">The sponsor school, address, contact, phone, and email will be copied to the practicum site when the learner is created.</p>
    @endif
    <div class="field-grid">
    @php $column = 0; @endphp
    @foreach($fields as $name => $field)
        @if(($recordsNamesRow ?? false) && $name === 'first_name')<div class="records-name-fields">@endif
        @php
            $raw = $student->exists ? $student->getRawOriginal($name) : ($student->getAttributes()[$name] ?? null);
            $formatted = match ($field[1]) {
                'date' => $raw ? substr($raw, 0, 10) : '',
                'datetime' => $raw ? str_replace(' ', 'T', substr($raw, 0, 19)) : '',
                default => $raw,
            };
            $value = old($name, $formatted);
            $asCheckbox = $field[1] === 'nullable_boolean' && (($recordsCheckboxes ?? false)
                || in_array($name, \App\Billing\StudentFields::RECORD_CHECKBOXES, true));
            $help = ($field[1] === 'checkbox' || $asCheckbox)
                ? (\App\Billing\StudentFields::CHECKBOX_HELP[$name] ?? null) : null;
            $wide = $field[1] === 'textarea';
            $nameInRow = ($recordsNamesRow ?? false) && in_array($name, ['first_name', 'middle_name', 'last_name'], true);
            $alignEnd = ! $nameInRow && ! $wide && $column === 1;
            $column = ($wide || $nameInRow) ? 0 : 1 - $column;
        @endphp
        <div class="field-row {{ $wide ? 'wide-field' : '' }} {{ $alignEnd ? 'help-align-end' : '' }}">
            <span>
                <label for="student-field-{{ $name }}">{{ $field[0] }}</label>
                @if($help)
                    <span class="field-help" tabindex="0" role="img" aria-label="About {{ $field[0] }}" aria-describedby="field-help-{{ $name }}">ⓘ<span class="field-tooltip" id="field-help-{{ $name }}" role="tooltip">{{ $help }}</span></span>
                @endif
            </span>
            @if($field[1] === 'checkbox')
                <input type="hidden" name="{{ $name }}" value="{{ $name === 'hasenrolled' ? '0' : ($raw === null ? '' : '0') }}">
                <input type="checkbox" name="{{ $name }}" value="1" @checked($value) id="student-field-{{ $name }}" @if($help) aria-describedby="field-help-{{ $name }}" @endif>
            @elseif($asCheckbox)
                <input type="hidden" name="{{ $name }}" value="0">
                <input type="checkbox" name="{{ $name }}" value="1" @checked($value) id="student-field-{{ $name }}" @if($help) aria-describedby="field-help-{{ $name }}" @endif>
            @elseif($field[1] === 'nullable_boolean')
                <select name="{{ $name }}" id="student-field-{{ $name }}">
                    <option value="" @selected($value === null || $value === '')>Not specified</option>
                    <option value="1" @selected($value !== null && $value !== '' && (int) $value === 1)>Yes</option>
                    <option value="0" @selected($value !== null && $value !== '' && (int) $value === 0)>No</option>
                </select>
            @elseif($field[1] === 'textarea')
                <textarea name="{{ $name }}" id="student-field-{{ $name }}" rows="{{ in_array($name, ['delivery_method', 'previous_mont_exp'], true) ? 4 : 2 }}">{{ $value }}</textarea>
            @elseif($field[1] === 'timezone')
                <select name="{{ $name }}" id="student-field-{{ $name }}">
                    <option value="">Not specified</option>
                    @foreach(\DateTimeZone::listIdentifiers() as $timezone)
                        <option value="{{ $timezone }}" @selected($value === $timezone)>{{ $timezone }}</option>
                    @endforeach
                </select>
            @elseif($field[1] === 'choice')
                <select name="{{ $name }}" id="student-field-{{ $name }}">
                    <option value="" @selected($value === null || $value === '')>Not specified</option>
                    @foreach($field[2] as $option)
                        <option value="{{ $option }}" @selected($value === $option)>{{ $option }}</option>
                    @endforeach
                </select>
            @elseif($field[1] === 'program')
                <select name="{{ $name }}" id="student-field-{{ $name }}">
                    <option value="">No program</option>
                    @foreach($programs as $program)
                        <option value="{{ $program->id }}" @selected((string) $value === (string) $program->id)>{{ $program->program }}{{ $program->staged ? ' (staged)' : '' }}</option>
                    @endforeach
                </select>
            @elseif($field[1] === 'access_status')
                <select name="{{ $name }}" id="student-field-{{ $name }}">
                    <option value="">Not specified</option>
                    @foreach($accessStatuses as $status)
                        <option value="{{ $status->id }}" @selected((string) $value === (string) $status->id)>{{ $status->status }}</option>
                    @endforeach
                </select>
            @elseif($field[1] === 'flag')
                <select name="{{ $name }}" id="student-field-{{ $name }}">
                    <option value="{{ $value ?: 0 }}" selected>{{ $value > 0 ? 'Flagged' : 'Not Flagged' }}</option>
                    <option value="0">Not Flagged</option><option value="10">Flagged</option>
                </select>
            @else
                <input name="{{ $name }}" id="student-field-{{ $name }}" type="{{ match ($field[1]) { 'date' => 'date', 'datetime' => 'datetime-local', default => 'text' } }}"
                    value="{{ $value }}" @if(isset($field[2])) maxlength="{{ $field[2] }}" @endif
                    @if($field[1] === 'datetime') step="1" @endif
                    @if($field[1] === 'money') inputmode="decimal" @endif>
            @endif
        </div>
        @if(($recordsNamesRow ?? false) && $name === 'last_name')</div>@endif
    @endforeach
    </div>
</fieldset>
