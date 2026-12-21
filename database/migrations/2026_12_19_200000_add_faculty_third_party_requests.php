<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('faculty_document_types', function (Blueprint $table) {
            $table->boolean('third_party')->default(false);
            $table->unsignedSmallInteger('third_party_count')->default(1);
            $table->unsignedInteger('third_party_reminder_days')->default(1);
            $table->string('third_party_method', 20)->default('upload');
            $table->string('third_party_form_url', 2048)->nullable();
            $table->string('third_party_pdf_path')->nullable();
        });

        Schema::create('faculty_third_party_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('case_id')->constrained('faculty_document_cases')->cascadeOnDelete();
            $table->foreignId('document_type_id')->constrained('faculty_document_types')->restrictOnDelete();
            $table->unsignedSmallInteger('required_count');
            $table->unsignedInteger('reminder_days');
            $table->string('method', 20);
            $table->string('form_url', 2048)->nullable();
            $table->string('pdf_path')->nullable();
            $table->string('position', 255)->nullable();
            $table->timestamps();
            $table->unique(['case_id', 'document_type_id'], 'faculty_tp_case_type_unique');
        });

        Schema::create('faculty_third_party_invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('request_id')->constrained('faculty_third_party_requests')->cascadeOnDelete();
            $table->string('name');
            $table->string('email');
            $table->char('token_hash', 64)->unique('faculty_tp_token_unique');
            $table->text('token_encrypted');
            $table->timestamp('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('last_sent_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->boolean('reopened')->default(false);
            $table->timestamps();
        });

        Schema::create('faculty_third_party_submissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invitation_id')->constrained('faculty_third_party_invitations')->cascadeOnDelete();
            $table->foreignId('upload_id')->constrained('faculty_document_uploads')->restrictOnDelete();
            $table->json('form_data')->nullable();
            $table->timestamp('submitted_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('faculty_third_party_submissions');
        Schema::dropIfExists('faculty_third_party_invitations');
        Schema::dropIfExists('faculty_third_party_requests');
        Schema::table('faculty_document_types', function (Blueprint $table) {
            $table->dropColumn(['third_party', 'third_party_count', 'third_party_reminder_days',
                'third_party_method', 'third_party_form_url', 'third_party_pdf_path']);
        });
    }
};
