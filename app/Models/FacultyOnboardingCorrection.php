<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FacultyOnboardingCorrection extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'completed_at' => 'immutable_datetime',
            'notified_at' => 'immutable_datetime',
            'notification_claimed_at' => 'immutable_datetime',
        ];
    }

    public function referral(): BelongsTo
    {
        return $this->belongsTo(FacultyReferral::class, 'referral_id');
    }

    public function documentType(): BelongsTo
    {
        return $this->belongsTo(FacultyDocumentType::class, 'document_type_id');
    }

    public function invitation(): BelongsTo
    {
        return $this->belongsTo(FacultyThirdPartyInvitation::class, 'invitation_id');
    }
}
