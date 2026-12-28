<?php

namespace App\Faculty;

use App\Models\FacultyReferral;
use App\Workflows\EmailStep;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Throwable;

class FacultyReferralNotifications
{
    public function send(FacultyReferral $referral): bool
    {
        $recipients = EmailStep::addresses(OnboardingSettings::get()['records_email']);
        if ($recipients === []) {
            throw new RuntimeException('Faculty onboarding Records notification recipients are not configured.');
        }
        $claimed = FacultyReferral::whereKey($referral->id)->whereNull('notified_at')
            ->where(fn ($query) => $query->whereNull('notification_claimed_at')
                ->orWhere('notification_claimed_at', '<', now()->subMinutes(10)))
            ->update(['notification_claimed_at' => now()]);
        if (! $claimed) {
            return false;
        }
        try {
            $referral->load('documentCase.faculty');
            $url = route('faculty-referrals.show', $referral, true);
            $text = "A new faculty candidate has been referred: {$referral->documentCase->faculty->displayName()}.\n\nReview the referral:\n{$url}";
            $sent = Mail::raw($text, fn ($message) => $message->to($recipients)->subject('New faculty referral'));
            if ($sent === null) {
                throw new RuntimeException('The faculty referral notification was cancelled.');
            }
            $referral->forceFill(['notified_at' => now(), 'notification_claimed_at' => null])->save();
        } catch (Throwable $exception) {
            $referral->forceFill(['notification_claimed_at' => null])->save();
            throw $exception;
        }

        return true;
    }
}
