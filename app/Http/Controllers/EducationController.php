<?php

namespace App\Http\Controllers;

use App\Billing\EditLocks;
use App\Billing\EducationFields;
use App\Billing\RecordsFields;
use App\Billing\RecordsSearch;
use App\Billing\RecordVersion;
use App\Billing\StudentEdits;
use App\Models\Program;
use App\Models\Student;
use App\Models\StudentEducationField;
use App\Models\StudentPracticumVisit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class EducationController extends Controller
{
    public function index(Request $request)
    {
        $filters = RecordsSearch::filters($request);
        $query = Student::query()->with('program')
            ->where(fn ($query) => $query->where('archived', false)->orWhereNull('archived'));
        RecordsSearch::apply($query, $filters);

        return view('education.index', [
            'students' => $query->orderBy('id')->paginate(40)->withQueryString(),
            'programs' => Program::orderBy('id')->get(),
            'fields' => RecordsFields::fields(),
            'accessStatuses' => DB::table('student_access_statuses')->orderBy('id')->get(),
            'filters' => $filters,
            'searchFields' => RecordsSearch::fields(),
        ]);
    }

    public function edit(Request $request, Student $student)
    {
        $editLock = EditLocks::claim($request, $student);
        $student->load(['educationFields', 'practicumAgeCounts', 'practicumVisits']);
        $completedVisitCount = $student->practicumVisits->filter(fn ($visit) => $visit->isComplete())->count();

        return view('education.edit', [
            'student' => $student,
            'groups' => EducationFields::groups(),
            'programs' => Program::orderBy('id')->get(),
            'editLock' => $editLock,
            'ageCounts' => old('age_counts', $student->practicumAgeCounts->map(fn ($row) => [
                'age' => $row->age, 'children_count' => $row->children_count,
            ])->all()),
            'visits' => $student->practicumVisits,
            'completedVisitCount' => $completedVisitCount,
            'inProgressVisitCount' => $student->practicumVisits->count() - $completedVisitCount,
        ]);
    }

    public function storePracticumVisit(Request $request, Student $student)
    {
        $data = $this->practicumVisitData($request, creating: true, visitKey: 'new');
        $visit = new StudentPracticumVisit;
        $visit->forceFill(['student_id' => $student->id, ...$data['visit']])->save();

        return redirect()->route('education.edit', $student)->with('status', 'Practicum visit created.');
    }

    public function updatePracticumVisit(Request $request, Student $student, StudentPracticumVisit $visit)
    {
        $visit = $student->practicumVisits()->whereKey($visit->id)->firstOrFail();
        $data = $this->practicumVisitData($request, creating: false, visitKey: (string) $visit->id);
        $version = $data['version'];
        DB::transaction(function () use ($visit, $data, $version) {
            $locked = StudentPracticumVisit::whereKey($visit->id)->lockForUpdate()->firstOrFail();
            RecordVersion::check($locked, $version);
            $locked->forceFill($data['visit'])->save();
        });

        return redirect()->route('education.edit', $student)->with('status', 'Practicum visit updated.');
    }

    public function update(Request $request, Student $student)
    {
        $allowed = [...EducationFields::studentFieldNames(), ...EducationFields::educationFieldNames(),
            'age_counts', 'age_counts_present', 'version', '_token', '_method', '_edit_lock'];
        if ($unknown = array_diff(array_keys($request->all()), $allowed)) {
            throw ValidationException::withMessages(['fields' => 'This form may only change education workspace fields.']);
        }
        if ($request->user()->canUseEducationWorkspace()) {
            $permitted = [...EducationFields::practicumFieldNames(), 'age_counts_present', 'version', '_token', '_method', '_edit_lock'];
            abort_if(array_diff(array_keys($request->all()), $permitted), 403, 'Education users may only edit practicum information.');
        }
        $data = $request->validate([
            'version' => ['required', 'string'],
            ...EducationFields::studentRules(),
            ...EducationFields::educationRules(),
            'age_counts' => ['sometimes', 'array', 'max:50'],
            'age_counts.*' => ['required', 'array:age,children_count'],
            'age_counts.*.age' => ['required', 'string', 'max:64'],
            'age_counts.*.children_count' => ['required', 'integer', 'between:0,65535'],
            'age_counts_present' => ['sometimes', 'accepted'],
        ]);
        $version = $data['version'];
        unset($data['version']);
        $studentData = array_intersect_key($data, array_flip(EducationFields::studentFieldNames()));
        $educationData = array_intersect_key($data, array_flip(EducationFields::educationFieldNames()));
        $ageCounts = $data['age_counts'] ?? [];
        $updateAgeCounts = array_key_exists('age_counts', $data) || isset($data['age_counts_present']);

        DB::transaction(function () use ($student, $studentData, $educationData, $ageCounts, $updateAgeCounts, $version) {
            $updated = StudentEdits::update($student, $studentData, $version);
            $education = StudentEducationField::whereKey($updated->id)->first() ?? new StudentEducationField;
            $education->forceFill(['student_id' => $updated->id, ...$educationData])->save();
            if ($updateAgeCounts) {
                DB::table('student_practicum_age_counts')->where('student_id', $updated->id)->delete();
                $rows = [];
                foreach (array_values($ageCounts) as $index => $row) {
                    $rows[] = [
                        'student_id' => $updated->id,
                        'age' => $row['age'],
                        'children_count' => $row['children_count'],
                        'sort_order' => $index,
                    ];
                }
                if ($rows) {
                    DB::table('student_practicum_age_counts')->insert($rows);
                }
            }
        });

        return redirect()->route('education.edit', $student)->with('status', 'Education record saved.');
    }

    private function practicumVisitData(Request $request, bool $creating, string $visitKey): array
    {
        $extra = $creating ? [] : ['version', 'confirmed'];
        $allowed = ['visit', ...$extra, '_token', '_method', '_edit_lock'];
        if ($unknown = array_diff(array_keys($request->all()), $allowed)) {
            throw ValidationException::withMessages(['fields' => 'This form may only change practicum visit fields.']);
        }
        $keys = implode(',', array_keys(StudentPracticumVisit::FIELDS));
        $prefix = 'visit.'.$visitKey.'.';
        $textRules = $creating ? ['required', 'string', 'max:255'] : ['sometimes', 'nullable', 'string', 'max:255'];
        $dateRules = $creating ? ['required', 'date_format:Y-m-d'] : ['sometimes', 'nullable', 'date_format:Y-m-d'];
        $choiceRules = $creating
            ? ['required', 'string', Rule::in(StudentPracticumVisit::FORMATS)]
            : ['sometimes', 'nullable', 'string', Rule::in(StudentPracticumVisit::FORMATS)];
        $booleanRules = $creating ? ['required', 'boolean'] : ['sometimes', 'nullable', 'boolean'];
        $rules = [
            'visit' => ['required', 'array:'.$visitKey],
            'visit.'.$visitKey => ['required', 'array:'.$keys],
            $prefix.'assigned_field_consultant' => $textRules,
            $prefix.'anticipated_visit_date' => $dateRules,
            $prefix.'confirmed_visit_date' => $dateRules,
            $prefix.'actual_visit_date' => $dateRules,
            $prefix.'visit_format' => $choiceRules,
        ];
        foreach (StudentPracticumVisit::BOOLEAN_FIELDS as $field) {
            $rules[$prefix.$field] = $booleanRules;
        }
        if (! $creating) {
            $rules['version'] = ['required', 'string'];
            $rules['confirmed'] = ['required', 'accepted'];
        }

        $data = $request->validate($rules);
        $data['visit'] = $data['visit'][$visitKey];

        return $data;
    }
}
