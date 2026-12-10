<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->boolean('ec_overview')->nullable();
            $table->string('pronouns', 16)->nullable();
            $table->string('ig_name', 255)->nullable();
            $table->string('pa_name', 255)->nullable();
            $table->string('school_type', 16)->nullable();
            $table->boolean('alternative_practicum')->nullable();
            $table->boolean('coaching')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->dropColumn(['ec_overview', 'pronouns', 'ig_name', 'pa_name', 'school_type',
                'alternative_practicum', 'coaching']);
        });
    }
};
