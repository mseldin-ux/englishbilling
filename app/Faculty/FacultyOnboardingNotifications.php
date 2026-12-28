<?php

namespace App\Faculty;

use App\Models\Faculty;
use App\Models\FacultyOnboardingCorrection;
use App\Models\FacultyReferral;
use App\Models\FacultyThirdPartyInvitation;
use App\Workflows\EmailStep;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Throwable;

class FacultyOnboardingNotifications
{
    public function invitation(FacultyReferral $referral): bool
    {
        $referral->refresh();
        $version = $referral->invitation_version;
        $claimed = FacultyReferral::whereKey($referral->id)->where('invitation_version', $version)->whereIn('status', ['collecting', 'corrections'])
            ->whereNull('invitation_notified_at')->where(fn ($query) => $query->whereNull('invitation_claimed_at')
            ->orWhere('invitation_claimed_at', '<', now()->subMinutes(10)))->update(['invitation_claimed_at' => now()]);
        if (! $claimed) {
            return false;
        }
        try {
            $faculty = $referral->documentCase->faculty->fresh();
            if ($faculty->upload_token_revoked_at !== null) {
                throw new RuntimeException('The faculty portal link is revoked; Records must issue a new link.');
            }
            if (! $faculty->hasUsableUploadLink()) {
                app(FacultyDocumentNotifications::class)->issueLink($faculty, now()->addDays(60));
            }
            $service = app(FacultyDocumentNotifications::class);
            $service->send($faculty->fresh(), false, true, null, $referral->case_id, $referral->requirements_changed);
            $service->markMissingRequirementsNotified($faculty->fresh(), $referral->case_id);
            $updated = FacultyReferral::whereKey($referral->id)->where('invitation_version', $version)
                ->whereIn('status', ['collecting', 'corrections'])
                ->update(['invitation_notified_at' => now(), 'invitation_claimed_at' => null, 'requirements_changed' => false]);
        } catch (Throwable $exception) {
            FacultyReferral::whereKey($referral->id)->where('invitation_version', $version)->update(['invitation_claimed_at' => null]);
            throw $exception;
        }

        return $updated > 0;
    }

    public function ready(FacultyReferral $referral): bool
    {
        $referral->load('documentCase.faculty');
        $progress = DocumentProgress::for($referral->documentCase->faculty, $referral->case_id);
        if (! $progress['has_assignments'] || $progress['missing_count'] !== 0) {
            return false;
        }
        $recipients = EmailStep::addresses(OnboardingSettings::get()['records_email']);
        if ($recipients === []) {
            throw new RuntimeException('Faculty onboarding Records recipients are not configured.');
        }
        $version = $referral->ready_version;
        $claimed = FacultyReferral::whereKey($referral->id)->where('ready_version', $version)->whereIn('status', ['collecting', 'corrections'])
            ->whereNull('ready_notified_at')->where(fn ($query) => $query->whereNull('ready_claimed_at')
            ->orWhere('ready_claimed_at', '<', now()->subMinutes(10)))->update(['ready_claimed_at' => now()]);
        if (! $claimed) {
            return false;
        }
        try {
            $url = route('faculty-referrals.show', $referral, true);
            $name = $referral->documentCase->faculty->displayName();
            $sent = Mail::raw("All required materials have been received for {$name}. Please review the file:\n{$url}",
                fn ($message) => $message->to($recipients)->subject('Faculty onboarding ready for review'));
            if ($sent === null) {
                throw new RuntimeException('The faculty review notification was cancelled.');
            }
            FacultyReferral::whereKey($referral->id)->whereIn('status', ['collecting', 'corrections'])
                ->where('ready_version', $version)
                ->update(['ready_notified_at' => now(), 'ready_claimed_at' => null]);
        } catch (Throwable $exception) {
            FacultyReferral::whereKey($referral->id)->where('ready_version', $version)->update(['ready_claimed_at' => null]);
            throw $exception;
        }

        return true;
    }

    public function finance(FacultyReferral $referral): bool
    {
        $recipients = EmailStep::addresses(OnboardingSettings::get()['finance_email']);
        if ($recipients === []) {
            throw new RuntimeException('Faculty onboarding Finance recipients are not configured.');
        }
        $claimed = FacultyReferral::whereKey($referral->id)->where('status', 'approved')->whereNull('finance_notified_at')
            ->where(fn ($query) => $query->whereNull('finance_claimed_at')
                ->orWhere('finance_claimed_at', '<', now()->subMinutes(10)))->update(['finance_claimed_at' => now()]);
        if (! $claimed) {
            return false;
        }
        $referral->refresh()->load('documentCase.faculty');
        $version = $referral->approval_version;
        try {
            $url = route('faculty-referrals.show', $referral, true);
            $name = $referral->documentCase->faculty->displayName();
            $sent = Mail::raw("Faculty onboarding has been approved for {$name}.\n\nRecords can provide the approved file:\n{$url}",
                fn ($message) => $message->to($recipients)->subject('Faculty onboarding approved'));
            if ($sent === null) {
                throw new RuntimeException('The faculty Finance notification was cancelled.');
            }
            $referral->approvals()->where('version', $version)->update(['finance_notified_at' => now()]);
            FacultyReferral::whereKey($referral->id)->where('status', 'approved')->where('approval_version', $version)
                ->update(['finance_notified_at' => now(), 'finance_claimed_at' => null]);
        } catch (Throwable $exception) {
            FacultyReferral::whereKey($referral->id)->where('approval_version', $version)->update(['finance_claimed_at' => null]);
            throw $exception;
        }

        return true;
    }

    public function correction(FacultyOnboardingCorrection $correction): bool
    {
        $claimed = FacultyOnboardingCorrection::whereKey($correction->id)->whereNull('completed_at')->whereNull('notified_at')
            ->where(fn ($query) => $query->whereNull('notification_claimed_at')
                ->orWhere('notification_claimed_at', '<', now()->subMinutes(10)))->update(['notification_claimed_at' => now()]);
        if (! $claimed) {
            return false;
        }
        try {
            [$address, $url] = DB::transaction(function () use ($correction) {
                $correction->refresh()->load('referral.documentCase.faculty', 'documentType');
                $faculty = Faculty::whereKey($correction->referral->documentCase->faculty_id)->lockForUpdate()->firstOrFail();
                if ($correction->invitation_id !== null) {
                    $invitation = FacultyThirdPartyInvitation::whereKey($correction->invitation_id)->lockForUpdate()->firstOrFail();
                    if ($invitation->revoked_at !== null) {
                        throw new RuntimeException('The recommender invitation was revoked before the correction could be sent.');
                    }
                    if ($invitation->expires_at->isPast()) {
                        app(ThirdPartyRequests::class)->issueToken($invitation);
                    }

                    return [$invitation->email, route('faculty.third-party.portal', $invitation->token(), true)];
                }
                if (! $faculty->hasUsableUploadLink()) {
                    app(FacultyDocumentNotifications::class)->issueLink($faculty, now()->addDays(60));
                }

                return [$faculty->email, $faculty->uploadUrl()];
            });
            $name = $correction->documentType->name;
            $sent = Mail::raw("Records requests a correction to {$name}:\n\n{$correction->instructions}\n\nOpen your private page:\n{$url}",
                fn ($message) => $message->to($address)->subject('Faculty onboarding correction requested'));
            if ($sent === null) {
                throw new RuntimeException('The correction notification was cancelled.');
            }
            FacultyOnboardingCorrection::whereKey($correction->id)->whereNull('completed_at')
                ->where('invitation_id', $correction->invitation_id)->update(['notified_at' => now(), 'notification_claimed_at' => null]);
        } catch (Throwable $exception) {
            FacultyOnboardingCorrection::whereKey($correction->id)->update(['notification_claimed_at' => null]);
            throw $exception;
        }

        return true;
    }
}
