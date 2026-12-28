<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('faculty_referrals', function (Blueprint $table) {
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('approval_version')->default(0);
            $table->timestamp('invitation_notified_at')->nullable();
            $table->timestamp('invitation_claimed_at')->nullable();
            $table->timestamp('ready_notified_at')->nullable();
            $table->timestamp('ready_claimed_at')->nullable();
            $table->unsignedBigInteger('ready_version')->default(0);
            $table->timestamp('finance_notified_at')->nullable();
            $table->timestamp('finance_claimed_at')->nullable();
        });
        Schema::create('faculty_onboarding_corrections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('referral_id')->constrained('faculty_referrals')->restrictOnDelete();
            $table->foreignId('document_type_id')->constrained('faculty_document_types')->restrictOnDelete();
            $table->foreignId('invitation_id')->nullable()->constrained('faculty_third_party_invitations')->restrictOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('instructions');
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('notified_at')->nullable();
            $table->timestamp('notification_claimed_at')->nullable();
            $table->timestamps();
        });
        Schema::create('faculty_onboarding_approvals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('referral_id')->constrained('faculty_referrals')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('version');
            $table->timestamp('approved_at');
            $table->timestamp('finance_notified_at')->nullable();
            $table->timestamps();
            $table->unique(['referral_id', 'version'], 'faculty_onboarding_approvals_version_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('faculty_onboarding_approvals');
        Schema::dropIfExists('faculty_onboarding_corrections');
        Schema::table('faculty_referrals', function (Blueprint $table) {
            $table->dropConstrainedForeignId('approved_by');
            $table->dropColumn(['approved_at', 'approval_version', 'invitation_notified_at', 'invitation_claimed_at', 'ready_notified_at', 'ready_claimed_at', 'ready_version', 'finance_notified_at', 'finance_claimed_at']);
        });
    }
};
