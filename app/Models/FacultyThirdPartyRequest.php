<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FacultyThirdPartyRequest extends Model
{
    protected $guarded = ['id'];

    public function documentCase(): BelongsTo
    {
        return $this->belongsTo(FacultyDocumentCase::class, 'case_id');
    }

    public function documentType(): BelongsTo
    {
        return $this->belongsTo(FacultyDocumentType::class, 'document_type_id');
    }

    public function invitations(): HasMany
    {
        return $this->hasMany(FacultyThirdPartyInvitation::class, 'request_id');
    }
}
