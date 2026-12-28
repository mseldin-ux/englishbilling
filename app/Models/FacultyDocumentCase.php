<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class FacultyDocumentCase extends Model
{
    public const SUBJECT_TYPE = 'faculty_document_cases';

    public const WORKFLOW = 'faculty-documents';

    protected $guarded = ['id'];

    public function faculty(): BelongsTo
    {
        return $this->belongsTo(Faculty::class);
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(FacultySetAssignment::class, 'case_id');
    }

    public function thirdPartyRequests(): HasMany
    {
        return $this->hasMany(FacultyThirdPartyRequest::class, 'case_id');
    }

    public function referral(): HasOne
    {
        return $this->hasOne(FacultyReferral::class, 'case_id');
    }

    public function workflowRun(): HasOne
    {
        return $this->hasOne(WorkflowRun::class, 'subject_id')
            ->where('workflow', self::WORKFLOW)
            ->where('subject_type', self::SUBJECT_TYPE);
    }
}
