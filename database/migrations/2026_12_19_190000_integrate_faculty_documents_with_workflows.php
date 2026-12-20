<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const WORKFLOW = 'faculty-documents';

    private const SUBJECT_TYPE = 'faculty_document_cases';

    private const STEP = 'collect-documents';

    public function up(): void
    {
        if (! Schema::hasTable('faculty_document_cases')) {
            Schema::create('faculty_document_cases', function (Blueprint $table) {
                $table->id();
                $table->foreignId('faculty_id')->constrained('faculties')->cascadeOnDelete();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->index(['faculty_id', 'id']);
            });
        }

        if (! Schema::hasColumn('faculty_set_assignments', 'case_id')) {
            Schema::table('faculty_set_assignments', function (Blueprint $table) {
                $table->foreignId('case_id')->nullable()->constrained('faculty_document_cases')->restrictOnDelete();
            });
        }

        foreach (DB::table('faculty_set_assignments')->whereNull('case_id')->distinct()->pluck('faculty_id') as $facultyId) {
            $now = now();
            $caseId = DB::table('faculty_document_cases')
                ->where('faculty_id', $facultyId)
                ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('faculty_set_assignments')
                    ->whereColumn('faculty_set_assignments.case_id', 'faculty_document_cases.id'))
                ->value('id');
            $caseId ??= DB::table('faculty_document_cases')->insertGetId([
                'faculty_id' => $facultyId, 'created_at' => $now, 'updated_at' => $now,
            ]);
            DB::table('faculty_set_assignments')->where('faculty_id', $facultyId)->whereNull('case_id')
                ->update(['case_id' => $caseId]);
        }

        $cases = DB::table('faculty_document_cases as cases')
            ->join('faculty_set_assignments as assignments', 'assignments.case_id', '=', 'cases.id')
            ->distinct()->get(['cases.id', 'cases.faculty_id']);
        foreach ($cases as $case) {
            DB::transaction(function () use ($case) {
                $now = now();
                $caseId = (int) $case->id;
                $complete = $this->caseIsComplete($caseId);
                $createdAt = DB::table('faculty_set_assignments')->where('case_id', $caseId)->min('created_at') ?? $now;
                $run = DB::table('workflow_runs')
                    ->where('workflow', self::WORKFLOW)->where('subject_type', self::SUBJECT_TYPE)
                    ->where('subject_id', $caseId)->first();
                $runId = $run?->id ?? DB::table('workflow_runs')->insertGetId([
                    'workflow' => self::WORKFLOW,
                    'subject_type' => self::SUBJECT_TYPE,
                    'subject_id' => $caseId,
                    'status' => $complete ? 'completed' : 'active',
                    'current_step' => $complete ? null : self::STEP,
                    'completed_at' => $complete ? $now : null,
                    'created_at' => $createdAt,
                    'updated_at' => $now,
                ]);
                if ($run !== null) {
                    DB::table('workflow_runs')->where('id', $runId)->update([
                        'status' => $complete ? 'completed' : 'active',
                        'current_step' => $complete ? null : self::STEP,
                        'completed_at' => $complete ? $now : null,
                        'updated_at' => $now,
                    ]);
                }

                $stepExists = DB::table('workflow_steps')->where('workflow_run_id', $runId)
                    ->where('step', self::STEP)->exists();
                if (! $stepExists) {
                    DB::table('workflow_steps')->insert([
                        'workflow_run_id' => $runId,
                        'step' => self::STEP,
                        'position' => 1,
                        'status' => $complete ? 'done' : 'waiting',
                        'reached_at' => $createdAt,
                        'completed_at' => $complete ? $now : null,
                        'created_at' => $createdAt,
                        'updated_at' => $now,
                    ]);
                }
                if (! DB::table('workflow_events')->where('workflow_run_id', $runId)->where('action', 'started')->exists()) {
                    DB::table('workflow_events')->insert([
                        'workflow_run_id' => $runId,
                        'action' => 'started',
                        'created_at' => $createdAt,
                    ]);
                }
                if ($complete && ! DB::table('workflow_events')->where('workflow_run_id', $runId)->where('action', 'finished')->exists()) {
                    DB::table('workflow_events')->insert([
                        'workflow_run_id' => $runId,
                        'action' => 'finished',
                        'created_at' => $now,
                    ]);
                }
            });
        }

        if (! Schema::hasIndex('faculty_set_assignments', 'faculty_set_assignments_faculty_id_index')) {
            Schema::table('faculty_set_assignments', function (Blueprint $table) {
                $table->index('faculty_id', 'faculty_set_assignments_faculty_id_index');
            });
        }
        if (Schema::hasIndex('faculty_set_assignments', 'faculty_set_assignments_faculty_id_set_id_unique')) {
            Schema::table('faculty_set_assignments', function (Blueprint $table) {
                $table->dropUnique('faculty_set_assignments_faculty_id_set_id_unique');
            });
        }
        if (! Schema::hasIndex('faculty_set_assignments', 'faculty_assignment_case_set_unique')) {
            Schema::table('faculty_set_assignments', function (Blueprint $table) {
                $table->unique(['case_id', 'set_id'], 'faculty_assignment_case_set_unique');
            });
        }
    }

    public function down(): void
    {
        if (DB::table('faculty_set_assignments')->select('faculty_id', 'set_id')
            ->groupBy('faculty_id', 'set_id')->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException('Cannot roll back faculty document cycles while a set is assigned in multiple cycles.');
        }
        DB::table('workflow_runs')->where('workflow', self::WORKFLOW)->where('subject_type', self::SUBJECT_TYPE)->delete();
        if (Schema::hasIndex('faculty_set_assignments', 'faculty_assignment_case_set_unique')) {
            Schema::table('faculty_set_assignments', function (Blueprint $table) {
                $table->dropUnique('faculty_assignment_case_set_unique');
            });
        }
        if (! Schema::hasIndex('faculty_set_assignments', 'faculty_set_assignments_faculty_id_set_id_unique')) {
            Schema::table('faculty_set_assignments', function (Blueprint $table) {
                $table->unique(['faculty_id', 'set_id']);
            });
        }
        if (Schema::hasIndex('faculty_set_assignments', 'faculty_set_assignments_faculty_id_index')) {
            Schema::table('faculty_set_assignments', function (Blueprint $table) {
                $table->dropIndex('faculty_set_assignments_faculty_id_index');
            });
        }
        Schema::table('faculty_set_assignments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('case_id');
        });
        Schema::dropIfExists('faculty_document_cases');
    }

    private function caseIsComplete(int $caseId): bool
    {
        $requirements = DB::table('faculty_assignment_documents as requirement')
            ->join('faculty_set_assignments as assignment', 'assignment.id', '=', 'requirement.assignment_id')
            ->where('assignment.case_id', $caseId)
            ->get(['assignment.faculty_id', 'requirement.document_type_id']);

        foreach ($requirements as $requirement) {
            $currentGroups = [];
            $uploads = DB::table('faculty_document_uploads')
                ->where('faculty_id', $requirement->faculty_id)
                ->where('document_type_id', $requirement->document_type_id)
                ->orderBy('id')
                ->get(['file_group_id', 'reviewed_at']);

            foreach ($uploads as $upload) {
                $currentGroups[$upload->file_group_id ?? 'legacy'] = $upload->reviewed_at !== null;
            }

            if ($currentGroups === [] || in_array(false, $currentGroups, true)) {
                return false;
            }
        }

        return true;
    }
};
