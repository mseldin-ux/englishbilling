<?php

namespace App\Billing;

use App\Models\Student;
use Illuminate\Support\Facades\DB;

final class StudentHistory
{
    public static function snapshot(Student $student): array
    {
        return [
            'status' => $student->access_status_code,
            'date' => $student->access_change_date?->format('Y-m-d'),
            'cohort' => $student->cohort === '' ? null : $student->cohort,
        ];
    }

    public static function record(Student $student, ?array $before = null): void
    {
        $after = self::snapshot($student);
        $statusChanged = $before === null
            ? $after['status'] !== null || $after['date'] !== null
            : $before['status'] !== $after['status'] || $before['date'] !== $after['date'];
        if ($statusChanged) {
            if ($before !== null && ($before['status'] !== null || $before['date'] !== null)
                && ! DB::table('student_status_history')->where('student_id', $student->id)->exists()) {
                self::status($student, $before);
            }
            self::status($student, $after);
        }
        $cohortChanged = $before === null ? $after['cohort'] !== null : $before['cohort'] !== $after['cohort'];
        if ($cohortChanged) {
            if ($before !== null && $before['cohort'] !== null
                && ! DB::table('student_cohort_history')->where('student_id', $student->id)->exists()) {
                self::cohort($student, $before['cohort'], null);
            }
            self::cohort($student, $after['cohort'], today()->toDateString());
        }
    }

    private static function status(Student $student, array $values): void
    {
        DB::table('student_status_history')->insert(['student_id' => $student->id, 'status_code' => $values['status'],
            'event_date' => $values['date'], 'recorded_at' => now()]);
    }

    private static function cohort(Student $student, ?string $cohort, ?string $date): void
    {
        DB::table('student_cohort_history')->insert(['student_id' => $student->id, 'cohort' => $cohort,
            'changed_on' => $date, 'recorded_at' => now()]);
    }

    public static function for(Student $student): array
    {
        return [
            'statuses' => DB::table('student_status_history as h')
                ->leftJoin('student_access_statuses as s', 's.id', '=', 'h.status_code')
                ->where('h.student_id', $student->id)->orderByDesc('h.id')
                ->get(['h.id', 'h.status_code', 'h.event_date', 'h.revision', 's.status']),
            'cohorts' => DB::table('student_cohort_history')->where('student_id', $student->id)
                ->orderByDesc('id')->get(),
        ];
    }
}
