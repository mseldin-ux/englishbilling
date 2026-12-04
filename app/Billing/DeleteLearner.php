<?php

namespace App\Billing;

use App\Models\Student;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

final class DeleteLearner
{
    public static function delete(int $id, string $version): bool
    {
        $runs = DB::transaction(function () use ($id, $version) {
            $student = Student::whereKey($id)->lockForUpdate()->firstOrFail();
            RecordVersion::check($student, $version);
            if (EditLocks::current($id)) {
                throw ValidationException::withMessages(['student_id' => 'The learner is being edited. Release the editing lock before deleting.']);
            }
            $forms = DB::table('formsdata')->where('student_id', $id)->lockForUpdate()->pluck('id')->all();
            $grades = DB::table('finalgrades')->where('studentid', $id)->lockForUpdate()->pluck('id')->all();
            foreach (['formsdata' => $forms, 'finalgrades' => $grades] as $kind => $ids) {
                if (DB::table('form_edit_locks')->where('form_kind', $kind)->whereIn('form_id', $ids)
                    ->where('last_activity', '>', now()->timestamp - EditLocks::minutes() * 60)->lockForUpdate()->exists()) {
                    throw ValidationException::withMessages(['student_id' => 'A learner form is being edited. Release its editing lock before deleting.']);
                }
            }
            $orphanForms = DB::table('formsdata_history')->where('data->student_id', $id)
                ->whereNotIn('formsdata_id', DB::table('formsdata')->select('id'))->distinct()->pluck('formsdata_id')->all();
            $allForms = array_unique([...$forms, ...$orphanForms]);
            if (DB::table('formsdata_history')->whereIn('formsdata_id', $orphanForms)
                ->whereNotNull('data->student_id')->where('data->student_id', '!=', $id)->exists()) {
                throw ValidationException::withMessages(['student_id' => 'A previously deleted form has history for multiple learners. Review it before deleting.']);
            }
            $runs = DB::table('workflow_runs')->where('student_id', $id)
                ->orWhere(fn ($query) => $query->where('subject_type', 'formsdata')->whereIn('subject_id', $allForms))
                ->orWhereIn('id', DB::table('course_completion_invitations')->where('student_id', $id)->whereNotNull('workflow_run_id')->select('workflow_run_id'))
                ->lockForUpdate()->pluck('id')->all();
            $steps = DB::table('workflow_steps')->whereIn('workflow_run_id', $runs)->lockForUpdate()->get(['status']);
            if ($steps->contains(fn ($step) => $step->status === 'sending')) {
                throw ValidationException::withMessages(['student_id' => 'A workflow step is in progress. Wait for it to finish before deleting.']);
            }
            $enrollments = DB::table('student_enrollments')->where('student_id', $id)->pluck('id')->all();
            $stages = DB::table('student_stage_enrollments')->whereIn('enrollment_id', $enrollments)->pluck('id')->all();
            if (DB::table('students')->where('id', '!=', $id)->whereIn('current_enrollment_id', $enrollments)->exists()
                || DB::table('formsdata')->where('student_id', '!=', $id)->whereIn('enrollment_id', $enrollments)->exists()
                || DB::table('finalgrades')->where('studentid', '!=', $id)->whereIn('enrollment_id', $enrollments)->exists()) {
                throw ValidationException::withMessages(['student_id' => 'Another learner’s record refers to this learner’s enrollment. Correct the link before deleting.']);
            }
            $plans = DB::table('studentpaymentplans')->where('student_id', $id)->pluck('id')->all();
            if (DB::table('anticipatedpayment')->whereIn('studentpaymentplanid_id', $plans)
                ->where(fn ($query) => $query->whereNull('student_id')->orWhere('student_id', '!=', $id))->exists()) {
                throw ValidationException::withMessages(['student_id' => 'Another learner or an unassigned payment refers to this learner’s payment plan. Correct the link before deleting.']);
            }
            foreach (['studenttransactions', 'invoices', 'studentpaymentplans', 'anticipatedpayment', 'loas'] as $table) {
                if (DB::table($table)->where(fn ($query) => $query->whereIn('enrollment_id', $enrollments)->orWhereIn('stage_enrollment_id', $stages))
                    ->where(fn ($query) => $query->whereNull('student_id')->orWhere('student_id', '!=', $id))->exists()) {
                    throw ValidationException::withMessages(['student_id' => 'Another learner or an unassigned record refers to this learner’s enrollment. Correct the link before deleting.']);
                }
            }
            foreach (['invoice_stage_allocations' => 'invoices', 'transaction_stage_allocations' => 'studenttransactions'] as $table => $parent) {
                $foreign = $parent === 'invoices' ? 'invoice_id' : 'transaction_id';
                if (DB::table($table)->join($parent, "$parent.id", '=', "$table.$foreign")->whereIn("$table.stage_enrollment_id", $stages)
                    ->where(fn ($q) => $q->whereNull("$parent.student_id")->orWhere("$parent.student_id", '!=', $id))->exists()) {
                    throw ValidationException::withMessages(['student_id' => 'Another learner’s billing allocation refers to this learner’s stage. Correct the link before deleting.']);
                }
            }
            $invitations = DB::table('course_completion_invitations')->where('student_id', $id)->pluck('id')->all();
            if (DB::table('course_completions')->whereIn('invitation_id', $invitations)->where('student_id', '!=', $id)->exists()
                || DB::table('course_completion_invitations')->whereIn('workflow_run_id', $runs)->where('student_id', '!=', $id)->exists()
                || DB::table('course_completion_invitations')->whereIn('formsdata_id', $forms)->where('student_id', '!=', $id)->exists()
                || DB::table('workflow_runs')->whereIn('id', $runs)->whereNotNull('student_id')->where('student_id', '!=', $id)->exists()
                || DB::table('workflow_runs')->join('formsdata', 'formsdata.id', '=', 'workflow_runs.subject_id')
                    ->whereIn('workflow_runs.id', $runs)->where('workflow_runs.subject_type', 'formsdata')
                    ->where('formsdata.student_id', '!=', $id)->exists()) {
                throw ValidationException::withMessages(['student_id' => 'Another learner’s workflow record is linked to this learner. Correct the link before deleting.']);
            }
            DB::table('course_completions')->where('student_id', $id)->orWhereIn('invitation_id', $invitations)->delete();
            DB::table('course_completion_invitations')->whereIn('id', $invitations)->delete();
            foreach ($runs as $run) {
                DB::table('workflow_file_cleanup')->insertOrIgnore(['run_id' => $run]);
            }
            DB::table('workflow_runs')->whereIn('id', $runs)->delete();
            DB::table('formsdata_history')->whereIn('formsdata_id', $allForms)->orWhere('data->student_id', $id)->delete();
            DB::table('finalgrades_history')->whereIn('finalgradeid', $grades)->orWhere('data->studentid', $id)->delete();
            foreach (['formsdata' => $forms, 'finalgrades' => $grades] as $kind => $ids) {
                DB::table('form_edit_locks')->where('form_kind', $kind)->whereIn('form_id', $ids)->delete();
                DB::table($kind)->whereIn('id', $ids)->delete();
            }
            DB::table('anticipatedpayment')->where('student_id', $id)->delete();
            DB::table('studentpaymentplans')->where('student_id', $id)->delete();
            DB::table('studenttransactions')->where('student_id', $id)->delete();
            DB::table('invoices')->where('student_id', $id)->delete();
            DB::table('loas')->where('student_id', $id)->delete();
            DB::table('enrollment_events')->whereIn('enrollment_id', $enrollments)->delete();
            DB::table('students')->where('id', $id)->update(['current_enrollment_id' => null]);
            DB::table('student_stage_enrollments')->whereIn('enrollment_id', $enrollments)->delete();
            DB::table('student_enrollments')->whereIn('id', $enrollments)->delete();
            $student->delete();

            return $runs;
        });

        return self::cleanup($runs);
    }

    public static function cleanup(?array $runIds = null): bool
    {
        $query = DB::table('workflow_file_cleanup');
        if ($runIds !== null) {
            $query->whereIn('run_id', $runIds);
        }
        $success = true;
        foreach ($query->pluck('run_id') as $id) {
            $directory = 'workflows/'.(int) $id;
            if (Storage::disk('local')->directoryExists($directory) && ! Storage::disk('local')->deleteDirectory($directory)) {
                $success = false;

                continue;
            }
            DB::table('workflow_file_cleanup')->where('run_id', $id)->delete();
        }

        return $success;
    }
}
