<?php

namespace App\Faculty;

use App\Models\Faculty;
use App\Models\FacultyOnboardingCorrection;
use App\Models\FacultyReferral;
use App\Models\FacultySetAssignment;
use App\Models\FacultyThirdPartyRequest;
use Illuminate\Support\Collection;

class DocumentProgress
{
    /** @return array{assignments: Collection, missing_count: int, staff_missing_count: int, faculty_missing_count: int, unreviewed_count: int, has_assignments: bool, all_reviewed: bool, missing_type_ids: array<int>, faculty_missing_type_ids: array<int>} */
    public static function for(Faculty $faculty, ?int $caseId = null): array
    {
        $faculty->loadMissing([
            'setAssignments.set.documentTypes',
            'setAssignments.requirements.documentType',
            'uploads',
        ]);
        $uploads = $faculty->uploads;
        if ($caseId !== null && FacultyReferral::where('case_id', $caseId)->exists()) {
            $uploads = $uploads->where('case_id', $caseId);
        }
        $groupCurrent = fn ($items) => $items->groupBy('document_type_id')
            ->map(fn ($typeUploads) => $typeUploads
                ->groupBy(fn ($upload) => $upload->file_group_id ?? 'legacy')
                ->map(fn ($groupUploads) => $groupUploads->sortBy('id')->last())
                ->sortBy('id')->values());
        $currentUploads = $groupCurrent($uploads);

        $uniqueStatuses = [];
        $facultyAssignments = $caseId === null
            ? $faculty->setAssignments
            : $faculty->setAssignments->where('case_id', $caseId)->values();
        $referralCaseIds = FacultyReferral::whereIn('case_id', $facultyAssignments->pluck('case_id')->filter()->unique())
            ->pluck('case_id')->all();
        $caseUploads = collect($referralCaseIds)->mapWithKeys(fn ($id) => [$id => $groupCurrent($uploads->where('case_id', $id))]);
        $thirdPartyRequests = FacultyThirdPartyRequest::with('invitations.submissions.upload', 'invitations.submissions.attachments.upload')
            ->whereIn('case_id', $facultyAssignments->pluck('case_id')->filter()->unique())
            ->get()->keyBy(fn ($request) => $request->case_id.':'.$request->document_type_id);
        $pendingCorrections = FacultyOnboardingCorrection::whereNull('completed_at')
            ->whereHas('referral', fn ($query) => $query->whereIn('case_id', $facultyAssignments->pluck('case_id')->filter()->unique()))
            ->with('referral')->get()->groupBy(fn ($correction) => $correction->referral->case_id.':'.$correction->document_type_id);
        $assignments = $facultyAssignments->map(function (FacultySetAssignment $assignment) use ($currentUploads, $caseUploads, $thirdPartyRequests, $pendingCorrections, &$uniqueStatuses) {
            $assignmentUploads = $caseUploads->get($assignment->case_id, $currentUploads);
            $documents = $assignment->requirements->map(function ($requirement) use ($assignment, $assignmentUploads, $thirdPartyRequests, $pendingCorrections, &$uniqueStatuses) {
                $type = $requirement->documentType;
                $thirdParty = $thirdPartyRequests->get($assignment->case_id.':'.$type->id);
                $invitations = $thirdParty?->invitations->whereNull('revoked_at') ?? collect();
                $submissions = $invitations->filter(fn ($invitation) => ! $invitation->reopened)
                    ->map(fn ($invitation) => $invitation->submissions->sortByDesc('id')->first())
                    ->filter();
                $uploads = $thirdParty !== null
                    ? $submissions->flatMap(fn ($submission) => collect([$submission->upload])
                        ->concat($submission->attachments->map(fn ($attachment) => $attachment->upload)))->filter()->values()
                    : $assignmentUploads->get($type->id, collect());
                $unreviewedUploads = $uploads->whereNull('reviewed_at');
                $correctionCount = $pendingCorrections->get($assignment->case_id.':'.$type->id, collect())->count();
                $status = [
                    'type' => $type,
                    'uploads' => $uploads,
                    'upload' => $uploads->last(),
                    'third_party_request' => $thirdParty,
                    'third_party_submitted_count' => $submissions->count(),
                    'corrections_pending_count' => $correctionCount,
                    'missing' => $correctionCount > 0
                        || (! $requirement->optional && ($thirdParty !== null ? $submissions->count() < $thirdParty->required_count : $uploads->isEmpty())),
                    'optional' => (bool) $requirement->optional,
                    'needs_review' => $unreviewedUploads->isNotEmpty(),
                    'unreviewed_count' => $unreviewedUploads->count(),
                ];
                $uniqueStatuses[$assignment->case_id.':'.$type->id] = $status;

                return $status;
            });

            return ['assignment' => $assignment, 'documents' => $documents,
                'missing_count' => $documents->where('missing', true)->count(),
                'unreviewed_count' => $documents->sum('unreviewed_count'),
                'complete' => $documents->isNotEmpty()
                    && $documents->every(fn (array $document) => ! $document['missing'] && ! $document['needs_review'])];
        });

        $missingStatuses = collect($uniqueStatuses)->filter(fn (array $status) => $status['missing']);
        $missingTypeIds = $missingStatuses->pluck('type.id')->unique()->values()->all();
        $facultyMissingStatuses = $missingStatuses->filter(fn (array $status) => ! $status['type']->staff_provided);
        $facultyMissingTypeIds = $facultyMissingStatuses->pluck('type.id')->unique()->values()->all();
        $staffMissingCount = $missingStatuses->filter(fn (array $status) => $status['type']->staff_provided)->count();
        $missingCount = $missingStatuses->count();
        $unreviewedCount = collect($uniqueStatuses)->sum('unreviewed_count');
        $hasAssignments = $assignments->isNotEmpty();

        return [
            'assignments' => $assignments,
            'missing_count' => $missingCount,
            'staff_missing_count' => $staffMissingCount,
            'faculty_missing_count' => $facultyMissingStatuses->count(),
            'unreviewed_count' => $unreviewedCount,
            'has_assignments' => $hasAssignments,
            'all_reviewed' => $hasAssignments && $missingCount === 0 && $unreviewedCount === 0,
            'missing_type_ids' => $missingTypeIds,
            'faculty_missing_type_ids' => $facultyMissingTypeIds,
        ];
    }

    public static function currentCaseId(Faculty $faculty): ?int
    {
        $faculty->loadMissing('documentCases.workflowRun');
        $case = $faculty->documentCases->sortByDesc('id')->first();

        return in_array($case?->workflowRun?->status, ['active', 'paused', 'completed'], true)
            ? $case->id
            : null;
    }

    public static function forCurrent(Faculty $faculty): array
    {
        return self::for($faculty, self::currentCaseId($faculty) ?? 0);
    }
}
