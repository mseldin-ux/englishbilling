<?php

namespace App\Console\Commands;

use App\Faculty\DocumentProgress;
use App\Faculty\FacultyDocumentNotifications;
use App\Faculty\OnboardingSettings;
use App\Faculty\ThirdPartyRequests;
use App\Models\Faculty;
use App\Models\FacultyAssignmentDocument;
use App\Models\FacultyThirdPartyRequest;
use Illuminate\Console\Command;

class SendFacultyDocumentReminders extends Command
{
    protected $signature = 'faculty:send-document-reminders';

    protected $description = 'Email scheduled faculty document reminders and incomplete-set status summaries';

    public function handle(FacultyDocumentNotifications $notifications): int
    {
        $sent = 0;
        Faculty::query()->whereHas('setAssignments.requirements')
            ->with(['setAssignments.set', 'setAssignments.requirements.documentType', 'documentCases.workflowRun', 'uploads'])
            ->chunkById(100, function ($facultyMembers) use ($notifications, &$sent) {
                foreach ($facultyMembers as $faculty) {
                    if ($faculty->upload_token_revoked_at !== null) {
                        continue;
                    }
                    $case = $faculty->documentCases
                        ->filter(fn ($case) => $case->workflowRun?->status === 'active')
                        ->sortByDesc('id')->first();
                    if ($case === null) {
                        continue;
                    }
                    if ($case->referral !== null && ! in_array($case->referral->status, ['collecting', 'corrections'], true)) {
                        continue;
                    }
                    $assignments = $faculty->setAssignments->where('case_id', $case->id);
                    $progress = DocumentProgress::for($faculty, $case->id);
                    $missingTypeIds = $progress['faculty_missing_type_ids'];
                    if ($missingTypeIds === []) {
                        continue;
                    }
                    $dueRequirementIds = $assignments->flatMap(function ($assignment) use ($missingTypeIds) {
                        $frequency = $assignment->set->reminder_frequency ?? 1;
                        $dueBefore = now()->subDays($frequency);

                        return $assignment->requirements->filter(fn ($requirement) => in_array(
                            $requirement->document_type_id,
                            $missingTypeIds,
                        ) && ($requirement->last_reminded_at === null
                            || $requirement->last_reminded_at->lessThanOrEqualTo($dueBefore)))->pluck('id');
                    })->unique()->values();
                    if ($dueRequirementIds->isEmpty()) {
                        continue;
                    }
                    $dueTypeIds = $assignments->flatMap(fn ($assignment) => $assignment->requirements
                        ->whereIn('id', $dueRequirementIds))->pluck('document_type_id')->unique()->values()->all();
                    if (! $faculty->hasUsableUploadLink()) {
                        $notifications->issueLink($faculty, now()->addDays(60));
                        $faculty->refresh();
                    }
                    if ($notifications->send($faculty, true, false, $dueTypeIds, $case->id)) {
                        FacultyAssignmentDocument::whereIn('id', $dueRequirementIds)
                            ->update(['last_reminded_at' => now()]);
                        $sent++;
                    }
                }
            });

        $statusUpdates = $notifications->sendIncompleteSetStatusUpdates();
        $thirdPartySent = 0;
        FacultyThirdPartyRequest::query()->whereHas('documentCase.workflowRun', fn ($query) => $query->where('status', 'active'))
            ->with(['invitations', 'documentCase.assignments.requirements'])
            ->chunkById(100, function ($requests) use (&$thirdPartySent) {
                foreach ($requests as $request) {
                    if (! $request->documentCase->assignments->contains(fn ($assignment) => $assignment->requirements
                        ->contains('document_type_id', $request->document_type_id))) {
                        continue;
                    }
                    $active = $request->invitations->whereNull('revoked_at');
                    $referral = $request->documentCase->referral;
                    if ($referral !== null && ! in_array($referral->status, ['collecting', 'corrections'], true)) {
                        continue;
                    }
                    if ($referral === null && $active->whereNotNull('submitted_at')->where('reopened', false)->count() >= $request->required_count) {
                        continue;
                    }
                    $reminderDays = $referral === null ? $request->reminder_days : (int) OnboardingSettings::get()['reminder_days'];
                    foreach ($active as $invitation) {
                        if (($invitation->submitted_at !== null && ! $invitation->reopened)
                            || ($invitation->last_sent_at !== null
                                && $invitation->last_sent_at->addDays($reminderDays)->isFuture())) {
                            continue;
                        }
                        if (app(ThirdPartyRequests::class)->send($invitation)) {
                            $thirdPartySent++;
                        }
                    }
                }
            });
        $this->info("Sent {$sent} faculty reminder(s), {$thirdPartySent} third-party reminder(s), and {$statusUpdates} incomplete-set status update(s).");

        return self::SUCCESS;
    }
}
