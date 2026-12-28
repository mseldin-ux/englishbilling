<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Crypt;

class FacultyThirdPartyInvitation extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['token_hash', 'token_encrypted', 'draft_data'];

    protected function casts(): array
    {
        return ['expires_at' => 'immutable_datetime', 'revoked_at' => 'immutable_datetime',
            'last_sent_at' => 'immutable_datetime', 'submitted_at' => 'immutable_datetime', 'reopened' => 'boolean',
            'draft_data' => 'array'];
    }

    public function thirdPartyRequest(): BelongsTo
    {
        return $this->belongsTo(FacultyThirdPartyRequest::class, 'request_id');
    }

    public function submissions(): HasMany
    {
        return $this->hasMany(FacultyThirdPartySubmission::class, 'invitation_id');
    }

    public function token(): string
    {
        return Crypt::decryptString($this->token_encrypted);
    }
}
