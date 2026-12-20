<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StudentEducationField extends BillingModel
{
    protected $table = 'student_education_fields';

    protected $primaryKey = 'student_id';

    public $incrementing = false;

    protected function casts(): array
    {
        return [
            'practicum_packet_received' => 'boolean',
            'enrollment_agreement_received' => 'boolean',
            'practicum_start_date' => 'immutable_date',
            'anticipated_practicum_completion_date' => 'immutable_date',
            'actual_practicum_completion_date' => 'immutable_date',
        ];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }
}
