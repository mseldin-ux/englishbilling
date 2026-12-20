<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FacultyAssignmentDocument extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['last_reminded_at' => 'immutable_datetime'];
    }

    public function assignment(): BelongsTo
    {
        return $this->belongsTo(FacultySetAssignment::class, 'assignment_id');
    }

    public function documentType(): BelongsTo
    {
        return $this->belongsTo(FacultyDocumentType::class, 'document_type_id');
    }
}
