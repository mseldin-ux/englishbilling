<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->string('preferred_name')->nullable();
            $table->string('preferred_lang')->nullable();
            $table->string('timezone', 64)->nullable();
            $table->text('previous_mont_exp')->nullable();
        });

        Schema::create('student_education_fields', function (Blueprint $table) {
            $table->unsignedInteger('student_id')->primary();
            $table->foreign('student_id')->references('id')->on('students')->cascadeOnDelete();
            $table->string('cgms_coach')->nullable();
            $table->text('history_of_support_team_changes')->nullable();
            $table->boolean('practicum_packet_received')->nullable();
            $table->date('practicum_start_date')->nullable();
            $table->date('anticipated_practicum_completion_date')->nullable();
            $table->date('actual_practicum_completion_date')->nullable();
            $table->string('practicum_type', 64)->nullable();
            $table->string('practicum_type_other')->nullable();
            $table->string('supervising_teacher_credentials', 128)->nullable();
            $table->string('classroom_age_range')->nullable();
            $table->string('weekly_practicum_hours')->nullable();
            $table->text('practicum_site_change_history')->nullable();
        });

        Schema::create('student_practicum_age_counts', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('student_id');
            $table->foreign('student_id')->references('id')->on('students')->cascadeOnDelete();
            $table->string('age', 64);
            $table->unsignedSmallInteger('children_count');
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->index(['student_id', 'sort_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_practicum_age_counts');
        Schema::dropIfExists('student_education_fields');
        Schema::table('students', function (Blueprint $table) {
            $table->dropColumn(['preferred_name', 'preferred_lang', 'timezone', 'previous_mont_exp']);
        });
    }
};
