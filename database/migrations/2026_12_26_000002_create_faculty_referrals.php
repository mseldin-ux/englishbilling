<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('faculty_referrals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('case_id')->unique()->constrained('faculty_document_cases')->restrictOnDelete();
            $table->foreignId('submitted_by')->constrained('users')->restrictOnDelete();
            $table->string('director_name');
            $table->string('director_title');
            $table->string('position');
            $table->string('phone', 32);
            $table->boolean('has_degree');
            $table->text('other_contact')->nullable();
            $table->string('status', 32)->default('awaiting_setup');
            $table->string('level', 32)->nullable();
            $table->string('pathway', 32)->nullable();
            $table->string('contract_path')->nullable();
            $table->timestamp('setup_approved_at')->nullable();
            $table->foreignId('setup_approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('notified_at')->nullable();
            $table->timestamp('notification_claimed_at')->nullable();
            $table->timestamps();
        });
        Schema::create('faculty_referral_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('referral_id')->constrained('faculty_referrals')->cascadeOnDelete();
            $table->string('original_name');
            $table->string('path');
            $table->string('mime_type', 128);
            $table->string('kind', 20)->default('other');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('faculty_referral_attachments');
        Schema::dropIfExists('faculty_referrals');
    }
};
