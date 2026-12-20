<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FacultyDocumentSet extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'archived_at' => 'immutable_datetime',
            'status_frequency' => 'integer',
            'reminder_frequency' => 'integer',
            'status_last_notified_at' => 'immutable_datetime',
        ];
    }

    public function documentTypes(): BelongsToMany
    {
        return $this->belongsToMany(FacultyDocumentType::class, 'faculty_document_set_items', 'set_id', 'document_type_id');
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(FacultySetAssignment::class, 'set_id');
    }
}
