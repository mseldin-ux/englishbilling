<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('student_practicum_visits', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('student_id');
            $table->foreign('student_id')->references('id')->on('students')->cascadeOnDelete();
            $table->string('assigned_field_consultant')->nullable();
            $table->date('anticipated_visit_date')->nullable();
            $table->date('confirmed_visit_date')->nullable();
            $table->date('actual_visit_date')->nullable();
            $table->string('visit_format', 16)->nullable();
            foreach ([
                'evaluation_report_received', 'report_shared_with_al', 'report_shared_with_ig',
                'practicum_coordinator_review', 'fc_stipend_form_received',
            ] as $field) {
                $table->boolean($field)->nullable();
            }
            $table->index(['student_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_practicum_visits');
    }
};
