<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FacultyDocumentUpload extends Model
{
    public const CREDENTIAL_LEVELS = ['I/T', 'EC', 'EL I', 'EL II', 'EL I-II', 'SEC I', 'SEC II', 'SEC I-II', 'Admin', 'Other'];

    public const CREDENTIAL_AFFILIATIONS = ['AMI', 'AMS', 'CMF', 'IAPM', 'IMC', 'Independent', 'MA', 'MEPI', 'MIA', 'NCMPS', 'PAMS', 'Other'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'uploaded_at' => 'immutable_datetime',
            'reviewed_at' => 'immutable_datetime',
        ];
    }

    public function faculty(): BelongsTo
    {
        return $this->belongsTo(Faculty::class);
    }

    public function documentType(): BelongsTo
    {
        return $this->belongsTo(FacultyDocumentType::class, 'document_type_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
