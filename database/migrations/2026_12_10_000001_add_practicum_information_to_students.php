<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->mediumText('practicum_address')->nullable();
            $table->string('practicum_hos_name', 255)->nullable();
            $table->string('practicum_hos_phone', 64)->nullable();
            $table->string('practicum_hos_email', 255)->nullable();
            $table->string('practicum_teacher_name', 255)->nullable();
            $table->mediumText('practicum_teacher_contact')->nullable();
            $table->mediumText('practicum_notes')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->dropColumn([
                'practicum_address', 'practicum_hos_name', 'practicum_hos_phone', 'practicum_hos_email',
                'practicum_teacher_name', 'practicum_teacher_contact', 'practicum_notes',
            ]);
        });
    }
};
