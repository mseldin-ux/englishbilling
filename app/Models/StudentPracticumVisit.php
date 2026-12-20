<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StudentPracticumVisit extends BillingModel
{
    public const FORMATS = ['Virtual', 'In-Person'];

    public const FIELDS = [
        'assigned_field_consultant' => 'Assigned Field Consultant',
        'anticipated_visit_date' => 'Anticipated Visit Date',
        'confirmed_visit_date' => 'Confirmed Visit Date',
        'actual_visit_date' => 'Actual Visit Date',
        'visit_format' => 'Visit Format',
        'evaluation_report_received' => 'Evaluation Report Received',
        'report_shared_with_al' => 'Report Shared with Adult Learner',
        'report_shared_with_ig' => 'Report Shared with IG',
        'practicum_coordinator_review' => 'Practicum Coordinator Review',
        'fc_stipend_form_received' => 'FC Stipend Form Received',
    ];

    public const DATE_FIELDS = ['anticipated_visit_date', 'confirmed_visit_date', 'actual_visit_date'];

    public const BOOLEAN_FIELDS = [
        'evaluation_report_received', 'report_shared_with_al', 'report_shared_with_ig',
        'practicum_coordinator_review', 'fc_stipend_form_received',
    ];

    protected $table = 'student_practicum_visits';

    protected function casts(): array
    {
        return [
            'anticipated_visit_date' => 'immutable_date',
            'confirmed_visit_date' => 'immutable_date',
            'actual_visit_date' => 'immutable_date',
            ...array_fill_keys(self::BOOLEAN_FIELDS, 'boolean'),
        ];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function isComplete(): bool
    {
        if (trim((string) $this->assigned_field_consultant) === ''
            || ! in_array($this->visit_format, self::FORMATS, true)) {
            return false;
        }
        foreach (self::DATE_FIELDS as $field) {
            if (in_array($this->getRawOriginal($field), [null, ''], true)) {
                return false;
            }
        }
        foreach (self::BOOLEAN_FIELDS as $field) {
            if ($this->getAttribute($field) === null) {
                return false;
            }
        }

        return true;
    }
}
