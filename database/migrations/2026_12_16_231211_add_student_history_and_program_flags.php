<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('students')->whereNotNull('associate')->whereNotIn('associate', ['0', '1'])->exists()) {
            throw new RuntimeException('Cannot convert associate to a checkbox: existing non-boolean values must be reviewed first.');
        }
        Schema::table('students', function (Blueprint $table) {
            $table->boolean('associate')->nullable()->change();
            $table->boolean('auditing')->nullable();
        });
        Schema::create('student_status_history', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('student_id');
            $table->foreign('student_id')->references('id')->on('students')->cascadeOnDelete();
            $table->unsignedTinyInteger('status_code')->nullable();
            $table->foreign('status_code')->references('id')->on('student_access_statuses')->restrictOnDelete();
            $table->date('event_date')->nullable();
            $table->unsignedInteger('revision')->default(0);
            $table->timestamp('recorded_at');
        });
        Schema::create('student_cohort_history', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('student_id');
            $table->foreign('student_id')->references('id')->on('students')->cascadeOnDelete();
            $table->string('cohort')->nullable();
            $table->date('changed_on')->nullable();
            $table->timestamp('recorded_at');
        });
        $now = now();
        DB::table('students')->select('id', 'access_status_code', 'access_change_date', 'cohort')->orderBy('id')
            ->chunkById(500, function ($students) use ($now) {
                $statuses = [];
                $cohorts = [];
                foreach ($students as $student) {
                    if ($student->access_status_code !== null || $student->access_change_date !== null) {
                        $statuses[] = ['student_id' => $student->id, 'status_code' => $student->access_status_code,
                            'event_date' => $student->access_change_date, 'recorded_at' => $now];
                    }
                    if ($student->cohort !== null && $student->cohort !== '') {
                        $cohorts[] = ['student_id' => $student->id, 'cohort' => $student->cohort,
                            'changed_on' => null, 'recorded_at' => $now];
                    }
                }
                if ($statuses) {
                    DB::table('student_status_history')->insert($statuses);
                }
                if ($cohorts) {
                    DB::table('student_cohort_history')->insert($cohorts);
                }
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_cohort_history');
        Schema::dropIfExists('student_status_history');
        Schema::table('students', function (Blueprint $table) {
            $table->dropColumn('auditing');
            $table->string('associate')->nullable()->change();
        });
    }
};
