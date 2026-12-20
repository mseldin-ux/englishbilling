<?php

namespace App\Faculty;

use App\Models\Faculty;
use App\Models\FacultyDocumentCase;
use App\Models\User;
use App\Workflows\Workflows;

class FacultyDocumentWorkflowSync
{
    public function documentChanged(Faculty $faculty, int $documentTypeId, ?User $user = null): void
    {
        $faculty = $faculty->fresh();
        if ($faculty === null) {
            return;
        }

        $cases = $faculty->documentCases()
            ->whereHas('assignments.requirements', fn ($query) => $query->where('document_type_id', $documentTypeId))
            ->with(['workflowRun.steps'])
            ->get();

        foreach ($cases as $case) {
            $run = $case->workflowRun;
            if ($run === null) {
                continue;
            }

            if ($run->status === 'active') {
                Workflows::signalSubject(FacultyDocumentCase::SUBJECT_TYPE, $case->id);

                continue;
            }

            if ($run->status !== 'completed'
                || $run->steps->contains(fn ($step) => $step->status === 'skipped')
                || DocumentProgress::for($faculty, $case->id)['all_reviewed']) {
                continue;
            }

            Workflows::reopen($run, 'A required document was replaced or changed and needs to be reviewed again.', $user);
        }
    }
}
