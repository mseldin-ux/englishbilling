<?php

namespace App\Faculty;

use App\Models\Faculty;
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
        $currentUploads = $faculty->uploads
            ->groupBy('document_type_id')
            ->map(fn ($typeUploads) => $typeUploads
                ->groupBy(fn ($upload) => $upload->file_group_id ?? 'legacy')
                ->map(fn ($groupUploads) => $groupUploads->sortBy('id')->last())
                ->sortBy('id')
                ->values());

        $uniqueStatuses = [];
        $facultyAssignments = $caseId === null
            ? $faculty->setAssignments
            : $faculty->setAssignments->where('case_id', $caseId)->values();
        $thirdPartyRequests = FacultyThirdPartyRequest::with('invitations.submissions.upload')
            ->whereIn('case_id', $facultyAssignments->pluck('case_id')->filter()->unique())
            ->get()->keyBy(fn ($request) => $request->case_id.':'.$request->document_type_id);
        $assignments = $facultyAssignments->map(function (FacultySetAssignment $assignment) use ($currentUploads, $thirdPartyRequests, &$uniqueStatuses) {
            $documents = $assignment->requirements->map(function ($requirement) use ($assignment, $currentUploads, $thirdPartyRequests, &$uniqueStatuses) {
                $type = $requirement->documentType;
                $thirdParty = $thirdPartyRequests->get($assignment->case_id.':'.$type->id);
                $invitations = $thirdParty?->invitations->whereNull('revoked_at') ?? collect();
                $submissions = $invitations->filter(fn ($invitation) => ! $invitation->reopened)
                    ->map(fn ($invitation) => $invitation->submissions->sortByDesc('id')->first())
                    ->filter();
                $uploads = $thirdParty !== null
                    ? $submissions->map(fn ($submission) => $submission->upload)->filter()->values()
                    : $currentUploads->get($type->id, collect());
                $unreviewedUploads = $uploads->whereNull('reviewed_at');
                $status = [
                    'type' => $type,
                    'uploads' => $uploads,
                    'upload' => $uploads->last(),
                    'third_party_request' => $thirdParty,
                    'third_party_submitted_count' => $submissions->count(),
                    'missing' => $thirdParty !== null ? $submissions->count() < $thirdParty->required_count : $uploads->isEmpty(),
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
