<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('student_education_fields', function (Blueprint $table) {
            $table->string('highest_level_education', 64)->nullable();
            $table->boolean('enrollment_agreement_received')->nullable();
            $table->string('field_consultant')->nullable();
            $table->string('extension_instructional_guide')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('student_education_fields', function (Blueprint $table) {
            $table->dropColumn([
                'highest_level_education', 'enrollment_agreement_received',
                'field_consultant', 'extension_instructional_guide',
            ]);
        });
    }
};
