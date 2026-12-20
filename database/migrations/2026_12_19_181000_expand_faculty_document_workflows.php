<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('faculty_document_types', function (Blueprint $table) {
            $table->boolean('staff_provided')->default(false);
        });

        Schema::table('faculty_document_sets', function (Blueprint $table) {
            $table->string('notify')->nullable();
            $table->unsignedInteger('status_frequency')->nullable();
            $table->unsignedInteger('reminder_frequency')->default(1);
            $table->timestamp('status_last_notified_at')->nullable();
        });

        Schema::table('faculty_set_assignments', function (Blueprint $table) {
            $table->timestamp('completed_notified_at')->nullable();
        });

        Schema::table('faculty_document_uploads', function (Blueprint $table) {
            $table->uuid('file_group_id')->nullable();
            $table->index(
                ['faculty_id', 'document_type_id', 'file_group_id', 'id'],
                'fdu_file_group_index',
            );
        });
    }

    public function down(): void
    {
        Schema::table('faculty_document_uploads', function (Blueprint $table) {
            $table->dropIndex('fdu_file_group_index');
            $table->dropColumn('file_group_id');
        });

        Schema::table('faculty_set_assignments', function (Blueprint $table) {
            $table->dropColumn('completed_notified_at');
        });

        Schema::table('faculty_document_sets', function (Blueprint $table) {
            $table->dropColumn([
                'notify',
                'status_frequency',
                'reminder_frequency',
                'status_last_notified_at',
            ]);
        });

        Schema::table('faculty_document_types', function (Blueprint $table) {
            $table->dropColumn('staff_provided');
        });
    }
};
