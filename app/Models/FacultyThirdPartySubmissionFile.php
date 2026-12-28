<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FacultyThirdPartySubmissionFile extends Model
{
    protected $guarded = ['id'];

    public function submission(): BelongsTo
    {
        return $this->belongsTo(FacultyThirdPartySubmission::class, 'submission_id');
    }

    public function upload(): BelongsTo
    {
        return $this->belongsTo(FacultyDocumentUpload::class, 'upload_id');
    }
}
