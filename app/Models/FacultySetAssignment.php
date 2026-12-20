<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FacultySetAssignment extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'due_date' => 'immutable_date',
            'completed_notified_at' => 'immutable_datetime',
        ];
    }

    public function faculty(): BelongsTo
    {
        return $this->belongsTo(Faculty::class);
    }

    public function documentCase(): BelongsTo
    {
        return $this->belongsTo(FacultyDocumentCase::class, 'case_id');
    }

    public function set(): BelongsTo
    {
        return $this->belongsTo(FacultyDocumentSet::class, 'set_id');
    }

    public function requirements(): HasMany
    {
        return $this->hasMany(FacultyAssignmentDocument::class, 'assignment_id');
    }
}
