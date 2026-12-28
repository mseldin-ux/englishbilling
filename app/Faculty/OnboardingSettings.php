<?php

namespace App\Faculty;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class OnboardingSettings
{
    private const KEY = 'faculty-onboarding';

    public static function get(): array
    {
        $stored = DB::table('app_settings')->where('key', self::KEY)->value('value');

        return array_replace([
            'records_email' => '',
            'finance_email' => '',
            'reminder_days' => 2,
            'w9_path' => null,
            'invitation_subject' => 'Faculty documents are requested',
            'invitation_message' => 'You have been recommended as a new CGMS faculty member. Please complete the requirements below.',
        ], $stored === null ? [] : json_decode($stored, true, flags: JSON_THROW_ON_ERROR));
    }

    public static function save(array $settings, User $user): void
    {
        DB::table('app_settings')->updateOrInsert(['key' => self::KEY], [
            'value' => json_encode($settings, JSON_THROW_ON_ERROR),
            'updated_by' => $user->id,
            'updated_at' => now(),
            'created_at' => now(),
        ]);
    }
}
