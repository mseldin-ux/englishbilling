<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FacultyDocumentType extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'archived_at' => 'immutable_datetime',
            'staff_provided' => 'boolean',
            'third_party' => 'boolean',
        ];
    }

    public function sets(): BelongsToMany
    {
        return $this->belongsToMany(FacultyDocumentSet::class, 'faculty_document_set_items', 'document_type_id', 'set_id');
    }

    public function uploads(): HasMany
    {
        return $this->hasMany(FacultyDocumentUpload::class, 'document_type_id');
    }

    public function requirements(): HasMany
    {
        return $this->hasMany(FacultyAssignmentDocument::class, 'document_type_id');
    }
}
