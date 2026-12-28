<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('faculty_referrals', function (Blueprint $table) {
            $table->unsignedBigInteger('invitation_version')->default(0);
            $table->boolean('requirements_changed')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('faculty_referrals', function (Blueprint $table) {
            $table->dropColumn(['invitation_version', 'requirements_changed']);
        });
    }
};
