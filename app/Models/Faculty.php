<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Crypt;

class Faculty extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['upload_token_hash', 'upload_token_encrypted'];

    protected function casts(): array
    {
        return [
            'upload_token_expires_at' => 'immutable_datetime',
            'upload_token_revoked_at' => 'immutable_datetime',
        ];
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function findByUploadToken(string $token): ?self
    {
        if (preg_match('/^[A-Za-z0-9]{64}$/', $token) !== 1) {
            return null;
        }

        return self::where('upload_token_hash', self::hashToken($token))->first();
    }

    public function uploadToken(): string
    {
        return Crypt::decryptString($this->upload_token_encrypted);
    }

    public function uploadUrl(): string
    {
        return route('faculty.portal.show', ['token' => $this->uploadToken()], true);
    }

    public function hasUsableUploadLink(): bool
    {
        return $this->upload_token_hash !== null
            && $this->upload_token_encrypted !== null
            && $this->upload_token_revoked_at === null
            && $this->upload_token_expires_at?->isFuture() === true;
    }

    public function setAssignments(): HasMany
    {
        return $this->hasMany(FacultySetAssignment::class);
    }

    public function uploads(): HasMany
    {
        return $this->hasMany(FacultyDocumentUpload::class);
    }

    public function documentCases(): HasMany
    {
        return $this->hasMany(FacultyDocumentCase::class);
    }

    public function displayName(): string
    {
        return trim($this->first_name.' '.$this->last_name);
    }
}
