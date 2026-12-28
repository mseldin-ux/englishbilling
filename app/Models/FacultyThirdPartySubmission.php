<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FacultyThirdPartySubmission extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['form_data' => 'array', 'submitted_at' => 'immutable_datetime'];
    }

    public function invitation(): BelongsTo
    {
        return $this->belongsTo(FacultyThirdPartyInvitation::class, 'invitation_id');
    }

    public function upload(): BelongsTo
    {
        return $this->belongsTo(FacultyDocumentUpload::class, 'upload_id');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(FacultyThirdPartySubmissionFile::class, 'submission_id');
    }
}
