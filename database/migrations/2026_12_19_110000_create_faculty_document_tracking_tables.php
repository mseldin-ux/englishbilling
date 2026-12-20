<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('faculties', function (Blueprint $table) {
            $table->id();
            $table->string('first_name', 100);
            $table->string('last_name', 100);
            $table->string('email');
            $table->char('upload_token_hash', 64)->nullable()->unique();
            $table->text('upload_token_encrypted')->nullable();
            $table->timestamp('upload_token_expires_at')->nullable();
            $table->timestamp('upload_token_revoked_at')->nullable();
            $table->timestamps();
            $table->index(['last_name', 'first_name']);
            $table->index('email');
        });

        Schema::create('faculty_document_sets', function (Blueprint $table) {
            $table->id();
            $table->string('name', 128)->unique();
            $table->text('description')->nullable();
            $table->timestamps();
        });

        Schema::create('faculty_document_types', function (Blueprint $table) {
            $table->id();
            $table->string('name', 128)->unique();
            $table->text('instructions')->nullable();
            $table->timestamps();
        });

        Schema::create('faculty_document_set_items', function (Blueprint $table) {
            $table->foreignId('set_id')->constrained('faculty_document_sets')->cascadeOnDelete();
            $table->foreignId('document_type_id')->constrained('faculty_document_types')->cascadeOnDelete();
            $table->primary(['set_id', 'document_type_id']);
        });

        Schema::create('faculty_set_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('faculty_id')->constrained('faculties')->cascadeOnDelete();
            $table->foreignId('set_id')->constrained('faculty_document_sets')->restrictOnDelete();
            $table->date('due_date');
            $table->timestamps();
            $table->unique(['faculty_id', 'set_id']);
        });

        Schema::create('faculty_assignment_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('assignment_id')->constrained('faculty_set_assignments')->cascadeOnDelete();
            $table->foreignId('document_type_id')->constrained('faculty_document_types')->restrictOnDelete();
            $table->timestamp('last_reminded_at')->nullable();
            $table->timestamps();
            $table->unique(['assignment_id', 'document_type_id'], 'fad_assignment_type_unique');
            $table->index(['document_type_id', 'last_reminded_at'], 'fad_type_reminded_index');
        });

        Schema::create('faculty_document_uploads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('faculty_id')->constrained('faculties')->cascadeOnDelete();
            $table->foreignId('document_type_id')->constrained('faculty_document_types')->restrictOnDelete();
            $table->string('original_name', 255);
            $table->string('path');
            $table->string('mime_type', 128);
            $table->unsignedBigInteger('size');
            $table->timestamp('uploaded_at');
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['faculty_id', 'document_type_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('faculty_document_uploads');
        Schema::dropIfExists('faculty_assignment_documents');
        Schema::dropIfExists('faculty_set_assignments');
        Schema::dropIfExists('faculty_document_set_items');
        Schema::dropIfExists('faculty_document_types');
        Schema::dropIfExists('faculty_document_sets');
        Schema::dropIfExists('faculties');
    }
};
