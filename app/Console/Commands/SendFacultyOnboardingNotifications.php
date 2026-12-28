<?php

namespace App\Console\Commands;

use App\Faculty\FacultyOnboardingNotifications;
use App\Models\FacultyOnboardingCorrection;
use App\Models\FacultyReferral;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendFacultyOnboardingNotifications extends Command
{
    protected $signature = 'faculty:send-onboarding-notifications';

    protected $description = 'Send or retry faculty onboarding review, correction, and Finance notifications';

    public function handle(FacultyOnboardingNotifications $notifications): int
    {
        $failed = 0;
        $sent = 0;
        $send = function (string $kind, $model) use ($notifications, &$failed, &$sent) {
            try {
                $sent += (int) $notifications->$kind($model);
            } catch (Throwable $exception) {
                $failed++;
                Log::warning('Faculty onboarding notification failed.', ['kind' => $kind, 'id' => $model->id, 'exception' => $exception]);
            }
        };
        FacultyReferral::whereIn('status', ['collecting', 'corrections'])->whereNull('invitation_notified_at')
            ->chunkById(100, fn ($rows) => $rows->each(fn ($row) => $send('invitation', $row)));
        FacultyReferral::whereIn('status', ['collecting', 'corrections'])->whereNull('ready_notified_at')
            ->chunkById(100, fn ($rows) => $rows->each(fn ($row) => $send('ready', $row)));
        FacultyReferral::where('status', 'approved')->whereNull('finance_notified_at')
            ->chunkById(100, fn ($rows) => $rows->each(fn ($row) => $send('finance', $row)));
        FacultyOnboardingCorrection::whereNull('completed_at')->whereNull('notified_at')
            ->chunkById(100, fn ($rows) => $rows->each(fn ($row) => $send('correction', $row)));
        $this->info("Sent {$sent} faculty onboarding notification(s); {$failed} failed.");

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
