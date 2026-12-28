<?php

namespace App\Faculty;

use App\Mail\FacultyDocumentsMail;
use App\Mail\FacultySetCompletedMail;
use App\Mail\FacultySetStatusMail;
use App\Models\Faculty;
use App\Models\FacultyAssignmentDocument;
use App\Models\FacultyDocumentSet;
use App\Models\FacultyReferral;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use RuntimeException;

class FacultyDocumentNotifications
{
    public function issueLink(Faculty $faculty, \DateTimeInterface $expiresAt): void
    {
        $token = Str::random(64);
        $faculty->forceFill([
            'upload_token_hash' => Faculty::hashToken($token),
            'upload_token_encrypted' => Crypt::encryptString($token),
            'upload_token_expires_at' => $expiresAt,
            'upload_token_revoked_at' => null,
        ])->save();
    }

    public function send(
        Faculty $faculty,
        bool $reminder,
        bool $sendWithoutMissing = false,
        ?array $documentTypeIds = null,
        ?int $caseId = null,
        bool $requirementsChanged = false,
    ): bool {
        if (! $faculty->hasUsableUploadLink()) {
            throw new RuntimeException('Cannot send faculty document email without an active upload link.');
        }
        $progress = DocumentProgress::for($faculty, $caseId);
        $onboarding = $caseId !== null && FacultyReferral::where('case_id', $caseId)->exists();
        $documents = [];
        $otherPendingRecommenders = [];
        foreach ($progress['assignments'] as $assignmentStatus) {
            foreach ($assignmentStatus['documents'] as $document) {
                if ($onboarding && $reminder && ! $document['missing'] && $document['third_party_request'] !== null) {
                    foreach ($document['third_party_request']->invitations->whereNull('revoked_at')
                        ->filter(fn ($invitation) => $invitation->submitted_at === null || $invitation->reopened) as $invitation) {
                        $otherPendingRecommenders[$invitation->id] = $invitation->name;
                    }
                }
                if (! $document['missing'] || $document['type']->staff_provided
                    || ($documentTypeIds !== null && ! in_array($document['type']->id, $documentTypeIds))) {
                    continue;
                }
                $key = $document['type']->id;
                $sortDate = $assignmentStatus['assignment']->due_date->format('Y-m-d');
                if (! isset($documents[$key]) || $sortDate < $documents[$key]['sort_date']) {
                    $thirdParty = $document['third_party_request'];
                    $pending = $thirdParty?->invitations
                        ->whereNull('revoked_at')
                        ->filter(fn ($invitation) => $invitation->submitted_at === null || $invitation->reopened)
                        ->pluck('name')->values()->all() ?? [];
                    $documents[$key] = [
                        'name' => $document['type']->name,
                        'due_date' => $assignmentStatus['assignment']->due_date->format('M j, Y'),
                        'sort_date' => $sortDate,
                        'pending_recommenders' => $pending,
                        'responses_needed' => $thirdParty === null ? null : max(
                            $document['corrections_pending_count'],
                            $thirdParty->required_count - $document['third_party_submitted_count'],
                            0,
                        ),
                    ];
                }
            }
        }
        if ($documents === [] && ! $sendWithoutMissing) {
            return false;
        }
        $mailDocuments = array_values(array_map(fn (array $document) => [
            'name' => $document['name'], 'due_date' => $document['due_date'],
            'pending_recommenders' => $document['pending_recommenders'], 'responses_needed' => $document['responses_needed'],
        ], $documents));
        $settings = ! $reminder && $onboarding ? OnboardingSettings::get() : null;
        $sent = Mail::to($faculty->email)->send(new FacultyDocumentsMail(
            trim($faculty->first_name.' '.$faculty->last_name),
            $faculty->uploadUrl(),
            $faculty->upload_token_expires_at,
            $mailDocuments,
            $reminder,
            $settings['invitation_subject'] ?? null,
            $settings['invitation_message'] ?? null,
            array_values($otherPendingRecommenders),
            $requirementsChanged,
        ));
        if (($onboarding || $requirementsChanged) && $sent === null) {
            throw new RuntimeException('The faculty document email was cancelled before sending.');
        }

        return true;
    }

    public function markMissingRequirementsNotified(Faculty $faculty, ?int $caseId = null): void
    {
        $typeIds = DocumentProgress::for($faculty, $caseId)['faculty_missing_type_ids'];
        if ($typeIds === []) {
            return;
        }
        FacultyAssignmentDocument::query()->whereIn('document_type_id', $typeIds)
            ->whereHas('assignment', fn ($query) => $query->where('faculty_id', $faculty->id)
                ->when($caseId !== null, fn ($query) => $query->where('case_id', $caseId)))
            ->update(['last_reminded_at' => now()]);
    }

    public function sendCompletedSetNotifications(Faculty $faculty, ?int $caseId = null): int
    {
        $sent = 0;
        foreach (DocumentProgress::for($faculty, $caseId)['assignments'] as $status) {
            $assignment = $status['assignment'];
            $set = $assignment->set;
            if (! $status['complete'] || ! $set->notify || $assignment->completed_notified_at !== null) {
                continue;
            }

            Mail::to($set->notify)->send(new FacultySetCompletedMail(
                trim($faculty->first_name.' '.$faculty->last_name),
                $set->name,
            ));
            $assignment->forceFill(['completed_notified_at' => now()])->save();
            $sent++;
        }

        return $sent;
    }

    public function sendIncompleteSetStatusUpdates(): int
    {
        $sent = 0;
        $sets = FacultyDocumentSet::query()
            ->whereNotNull('notify')
            ->whereNotNull('status_frequency')
            ->with(['assignments.faculty', 'assignments.documentCase.workflowRun', 'assignments.requirements.documentType'])
            ->get();

        foreach ($sets as $set) {
            if ($set->status_last_notified_at !== null
                && $set->status_last_notified_at->addDays($set->status_frequency)->isFuture()) {
                continue;
            }

            $rows = [];
            foreach ($set->assignments as $assignment) {
                if ($assignment->documentCase?->workflowRun?->status !== 'active') {
                    continue;
                }
                $status = DocumentProgress::for($assignment->faculty, $assignment->case_id)['assignments']
                    ->first(fn (array $candidate) => $candidate['assignment']->id === $assignment->id);
                if ($status === null || $status['complete']) {
                    continue;
                }

                $rows[] = [
                    'faculty_name' => trim($assignment->faculty->first_name.' '.$assignment->faculty->last_name),
                    'faculty_email' => $assignment->faculty->email,
                    'due_date' => $assignment->due_date->format('M j, Y'),
                    'missing' => $status['documents']->filter(fn (array $document) => $document['missing'])
                        ->pluck('type.name')->all(),
                    'awaiting_review' => $status['documents']->filter(fn (array $document) => $document['needs_review'])
                        ->pluck('type.name')->all(),
                ];
            }

            if ($rows === []) {
                continue;
            }

            usort($rows, fn (array $left, array $right) => strcasecmp($left['faculty_name'], $right['faculty_name']));
            Mail::to($set->notify)->send(new FacultySetStatusMail($set->name, $rows));
            $set->forceFill(['status_last_notified_at' => now()])->save();
            $sent++;
        }

        return $sent;
    }
}
