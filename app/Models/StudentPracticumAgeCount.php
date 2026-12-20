<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StudentPracticumAgeCount extends BillingModel
{
    protected $table = 'student_practicum_age_counts';

    protected function casts(): array
    {
        return ['children_count' => 'integer', 'sort_order' => 'integer'];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }
}
