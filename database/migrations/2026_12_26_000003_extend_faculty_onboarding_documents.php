<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('faculty_document_types', function (Blueprint $table) {
            $table->string('onboarding_key', 64)->nullable()->unique('faculty_document_onboarding_key_unique');
        });
        Schema::table('faculty_document_uploads', function (Blueprint $table) {
            $table->foreignId('case_id')->nullable()->constrained('faculty_document_cases')->restrictOnDelete();
        });
        Schema::table('faculty_assignment_documents', function (Blueprint $table) {
            $table->boolean('optional')->default(false);
        });
        Schema::create('faculty_onboarding_forms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('case_id')->constrained('faculty_document_cases')->restrictOnDelete();
            $table->foreignId('document_type_id')->constrained('faculty_document_types')->restrictOnDelete();
            $table->json('data');
            $table->string('file_group_id', 36);
            $table->timestamps();
            $table->unique(['case_id', 'document_type_id'], 'faculty_onboarding_form_case_type_unique');
        });
        Schema::create('faculty_third_party_submission_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('submission_id')->constrained('faculty_third_party_submissions')->cascadeOnDelete();
            $table->foreignId('upload_id')->constrained('faculty_document_uploads')->restrictOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('faculty_third_party_submission_files');
        Schema::dropIfExists('faculty_onboarding_forms');
        Schema::table('faculty_assignment_documents', fn (Blueprint $table) => $table->dropColumn('optional'));
        Schema::table('faculty_document_uploads', fn (Blueprint $table) => $table->dropConstrainedForeignId('case_id'));
        Schema::table('faculty_document_types', function (Blueprint $table) {
            $table->dropUnique('faculty_document_onboarding_key_unique');
            $table->dropColumn('onboarding_key');
        });
    }
};
