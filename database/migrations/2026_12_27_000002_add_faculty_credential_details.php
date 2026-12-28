<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('faculty_document_uploads', function (Blueprint $table) {
            $table->string('credential_level', 32)->nullable();
            $table->string('credential_affiliation', 32)->nullable();
            $table->string('credential_program', 128)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('faculty_document_uploads', function (Blueprint $table) {
            $table->dropColumn(['credential_level', 'credential_affiliation', 'credential_program']);
        });
    }
};
