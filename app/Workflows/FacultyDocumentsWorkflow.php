<?php

namespace App\Workflows;

use App\Faculty\DocumentProgress;
use App\Models\FacultyDocumentCase;
use App\Models\WorkflowRun;

class FacultyDocumentsWorkflow implements Workflow
{
    public const KEY = 'faculty-documents';

    public const TRIGGER = 'faculty-document-case.created';

    public function key(): string
    {
        return self::KEY;
    }

    public function title(): string
    {
        return 'Faculty Documents';
    }

    public function trigger(): string
    {
        return self::TRIGGER;
    }

    public function subjectType(): string
    {
        return FacultyDocumentCase::SUBJECT_TYPE;
    }

    public function studentId(int $subjectId): ?int
    {
        return null;
    }

    public function programId(int $subjectId): ?int
    {
        return null;
    }

    public function steps(): array
    {
        return [
            'collect-documents' => new AwaitStep(
                'Collect and review faculty documents',
                'faculty-records',
                fn (WorkflowRun $run) => $this->completion($run),
                fn (WorkflowRun $run) => $this->context($run),
            ),
        ];
    }

    public function guide(): array
    {
        return [
            'collect-documents' => 'Waits until every document in the faculty member\'s active request has been uploaded and reviewed. An admin may skip this stage with a reason to close the workflow when outstanding documents are waived.',
        ];
    }

    private function completion(WorkflowRun $run): ?array
    {
        [$case, $progress] = $this->caseProgress($run);
        if ($case->referral !== null) {
            return $case->referral->status === 'approved' ? ['referral_id' => $case->referral->id] : null;
        }
        if ($case->assignments->isEmpty() || $progress['all_reviewed']) {
            return ['assignment_count' => $case->assignments->count()];
        }

        return null;
    }

    private function context(WorkflowRun $run): array
    {
        [$case, $progress] = $this->caseProgress($run);
        $documents = collect($progress['assignments'])->flatMap(fn (array $status) => $status['documents']);

        return [
            'Faculty member' => [$case->faculty->displayName(), route('faculty.show', $case->faculty)],
            'Email' => $case->faculty->email,
            'Document sets' => $case->assignments->map(fn ($assignment) => $assignment->set->name.' (due '.$assignment->due_date->format('M j, Y').')')->implode("\n"),
            'Missing documents' => $documents->filter(fn (array $document) => $document['missing'])
                ->pluck('type.name')->unique()->implode(', ') ?: 'None',
            'Awaiting review' => $documents->filter(fn (array $document) => $document['needs_review'])
                ->pluck('type.name')->unique()->implode(', ') ?: 'None',
        ];
    }

    /** @return array{FacultyDocumentCase, array} */
    private function caseProgress(WorkflowRun $run): array
    {
        $case = FacultyDocumentCase::with([
            'faculty.setAssignments.set',
            'faculty.setAssignments.requirements.documentType',
            'faculty.uploads',
            'assignments.set',
            'referral',
        ])->findOrFail($run->subject_id);

        return [$case, DocumentProgress::for($case->faculty, $case->id)];
    }
}
