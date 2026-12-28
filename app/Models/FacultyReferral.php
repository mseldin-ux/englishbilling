<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FacultyReferral extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['has_degree' => 'boolean', 'requirements_changed' => 'boolean', 'notified_at' => 'immutable_datetime',
            'notification_claimed_at' => 'immutable_datetime', 'setup_approved_at' => 'immutable_datetime',
            'approved_at' => 'immutable_datetime', 'ready_notified_at' => 'immutable_datetime',
            'invitation_notified_at' => 'immutable_datetime', 'invitation_claimed_at' => 'immutable_datetime',
            'ready_claimed_at' => 'immutable_datetime', 'finance_notified_at' => 'immutable_datetime',
            'finance_claimed_at' => 'immutable_datetime'];
    }

    public function documentCase(): BelongsTo
    {
        return $this->belongsTo(FacultyDocumentCase::class, 'case_id');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(FacultyReferralAttachment::class, 'referral_id');
    }

    public function corrections(): HasMany
    {
        return $this->hasMany(FacultyOnboardingCorrection::class, 'referral_id');
    }

    public function approvals(): HasMany
    {
        return $this->hasMany(FacultyOnboardingApproval::class, 'referral_id');
    }
}
