<?php

namespace App\Console\Commands;

use App\Faculty\DocumentProgress;
use App\Faculty\FacultyDocumentNotifications;
use App\Models\Faculty;
use App\Models\FacultyAssignmentDocument;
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
        $this->info("Sent {$sent} faculty reminder(s) and {$statusUpdates} incomplete-set status update(s).");

        return self::SUCCESS;
    }
}
