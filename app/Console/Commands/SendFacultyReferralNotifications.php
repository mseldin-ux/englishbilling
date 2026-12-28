<?php

namespace App\Console\Commands;

use App\Faculty\FacultyReferralNotifications;
use App\Faculty\OnboardingSettings;
use App\Models\FacultyReferral;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendFacultyReferralNotifications extends Command
{
    protected $signature = 'faculty:send-referral-notifications';

    protected $description = 'Retry unsent faculty referral notifications';

    public function handle(FacultyReferralNotifications $notifications): int
    {
        if (OnboardingSettings::get()['records_email'] === '') {
            $this->warn('Faculty referral notifications require configured Records recipients.');

            return self::FAILURE;
        }
        $failed = 0;
        $sent = 0;
        FacultyReferral::where('status', 'awaiting_setup')->whereNull('notified_at')->chunkById(100,
            function ($referrals) use ($notifications, &$failed, &$sent) {
                foreach ($referrals as $referral) {
                    try {
                        $sent += (int) $notifications->send($referral);
                    } catch (Throwable $exception) {
                        $failed++;
                        Log::warning('Faculty referral notification failed.', ['referral_id' => $referral->id, 'exception' => $exception]);
                    }
                }
            });
        $this->info("Sent {$sent} faculty referral notification(s); {$failed} failed.");

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
