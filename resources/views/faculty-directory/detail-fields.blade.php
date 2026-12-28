<div class="faculty-directory-grid">
    <label>Type <select name="kind" required>
        @foreach(\App\Models\FacultyDirectoryDetail::KINDS as $key => $label)<option value="{{ $key }}" @selected($detail->kind === $key)>{{ $label }}</option>@endforeach
    </select></label>
    <label>Degree, level, title or role <textarea name="name" rows="2">{{ $detail->name }}</textarea></label>
    <label>Institution or organization / location <textarea name="institution" rows="2">{{ $detail->institution }}</textarea></label>
    <label>Credential affiliation <input name="affiliation" value="{{ $detail->affiliation }}" maxlength="255"></label>
    <label>Credential program <input name="program" value="{{ $detail->program }}" maxlength="255"></label>
    <label>Start / award date <input name="start_date" value="{{ $detail->start_date }}" placeholder="YYYY, YYYY-MM or YYYY-MM-DD"></label>
    <label>End date (optional) <input name="end_date" value="{{ $detail->end_date }}" placeholder="YYYY, YYYY-MM or YYYY-MM-DD"></label>
    <label>Original date text <textarea name="source_date" rows="2">{{ $detail->source_date }}</textarea></label>
    <label>Activity type <textarea name="activity" rows="2">{{ $detail->activity }}</textarea></label>
    <label>Hours <input type="number" step="0.1" min="0" max="10000" name="hours" value="{{ $detail->hours }}"></label>
</div>
<label><input type="checkbox" name="ongoing" value="1" @checked($detail->ongoing)> Ongoing</label>
