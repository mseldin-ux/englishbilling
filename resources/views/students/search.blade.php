<form method="get" action="{{ route('students.index') }}" class="search-form">
    <div class="field-grid">
        <label>Keyword or Record id
            <input name="query" value="{{ $filters['query'] ?? '' }}">
        </label>
        <label>Show archived
            <input type="hidden" name="showall" value="0">
            <input type="checkbox" name="showall" value="1" @checked($filters['showall'] ?? false)>
        </label>
        <label>Include non-enrolled
            <input type="hidden" name="include_unenrolled" value="0">
            <input type="checkbox" name="include_unenrolled" value="1" @checked($filters['include_unenrolled'] ?? false)>
        </label>
        <label>Graduation Date <input type="date" name="graduation_date" value="{{ $filters['graduation_date'] ?? '' }}"></label>
        <label>Payment Due Between <input type="date" name="past_due_start" value="{{ $filters['past_due_start'] ?? '' }}"></label>
        <label>and <input type="date" name="past_due_end" value="{{ $filters['past_due_end'] ?? '' }}"></label>
        <label>Payer Type <input name="payment_type" value="{{ $filters['payment_type'] ?? '' }}"></label>
        <label title="Enter 0 to find blank or null transactions.">Transaction type
            <input name="transaction_type" value="{{ $filters['transaction_type'] ?? '' }}">
        </label>
        <label>Cohort <input name="cohort" value="{{ $filters['cohort'] ?? '' }}"></label>
        <label>IG name <input name="ig_name" value="{{ $filters['ig_name'] ?? '' }}"></label>
        <label>PA name <input name="pa_name" value="{{ $filters['pa_name'] ?? '' }}"></label>
        <label>Type of school
            <select name="school_type"><option value="">All</option>
                <option value="unknown" @selected(($filters['school_type'] ?? '') === 'unknown')>Not specified</option>
                @foreach(\App\Billing\StudentFields::SCHOOL_TYPES as $type)
                    <option value="{{ $type }}" @selected(($filters['school_type'] ?? '') === $type)>{{ ucfirst($type) }}</option>
                @endforeach
            </select>
        </label>
        @foreach(['comp_college' => 'College degree', 'self_directed' => 'Self Directed'] as $field => $label)
            <label>{{ $label }}
                <select name="{{ $field }}"><option value="">All</option>
                    <option value="1" @selected(($filters[$field] ?? '') === '1')>Yes</option>
                    <option value="0" @selected(($filters[$field] ?? '') === '0')>No</option>
                    <option value="unknown" @selected(($filters[$field] ?? '') === 'unknown')>Not specified</option>
                </select>
            </label>
        @endforeach
        <label>Program (including history)
            <select name="program_id"><option value="">All</option>
                @foreach(\App\Models\Program::orderBy('id')->get() as $searchProgram)
                    <option value="{{ $searchProgram->id }}" @selected(($filters['program_id'] ?? '') == $searchProgram->id)>{{ $searchProgram->program }}</option>
                @endforeach
            </select>
        </label>
        <label>Stage (including completed)
            <select name="stage"><option value="">All</option>@foreach(\App\Billing\Enrollments::STAGES as $number => $label)
                <option value="{{ $number }}" @selected(($filters['stage'] ?? '') == $number)>{{ $number }} — {{ $label }}</option>
            @endforeach</select>
        </label>
        <label>Program or stage started from <input type="date" name="start_from" value="{{ $filters['start_from'] ?? '' }}"></label>
        <label>through <input type="date" name="start_to" value="{{ $filters['start_to'] ?? '' }}"></label>
        <label>Stage started from <input type="date" name="stage_start_from" value="{{ $filters['stage_start_from'] ?? '' }}"></label>
        <label>through <input type="date" name="stage_start_to" value="{{ $filters['stage_start_to'] ?? '' }}"></label>
    </div>
    <fieldset><legend>Status (all selected filters must match)</legend>
        @foreach(['active'=>'Active','extension'=>'Extension','grad'=>'Graduated','ingroup'=>'In Group',
            'loa'=>'LOA','open'=>'Open Balance','pif'=>'Paid in Full','sus'=>'Suspended',
            'wd'=>'Withdrawn','flag'=>'Flagged'] as $key => $label)
            <label class="inline"><input type="checkbox" name="statuses[]" value="{{ $key }}"
                @checked(in_array($key, $filters['statuses'] ?? []))> {{ $label }}</label>
        @endforeach
        @php $sponsorship = $filters['sponsored'] ?? (in_array('spon', $filters['statuses'] ?? []) ? '1' : ''); @endphp
        <div class="sponsorship-filter">
            <label>Sponsored
                <select name="sponsored" title="No includes learners whose sponsorship is not specified.">
                    <option value="" @selected($sponsorship === '')>Any</option>
                    <option value="1" @selected($sponsorship === '1')>Yes</option>
                    <option value="0" @selected($sponsorship === '0')>No</option>
                    @if($sponsorship === 'unknown')
                        <option value="unknown" selected>Not specified (previous search)</option>
                    @endif
                </select>
            </label>
            @if(in_array('spon', $filters['statuses'] ?? []) && $sponsorship !== '1')
                <span class="hint">A previous Sponsored checkbox filter is also active; submitting replaces it with this selector.</span>
            @endif
        </div>
    </fieldset>
    <button type="submit">Find all</button>
    <button type="submit" formaction="{{ route('students.export') }}">Download matching records (TSV)</button>
    <a href="{{ route('students.index', ['reset' => 1]) }}">Clear form / Browse all</a>
</form>
