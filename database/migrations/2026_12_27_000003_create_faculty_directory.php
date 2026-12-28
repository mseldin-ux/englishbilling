<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('faculty_directory_intake_lock', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
        });
        DB::table('faculty_directory_intake_lock')->insert(['id' => 1]);
        Schema::create('faculty_directory', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->text('source_name_and_role')->nullable();
            $table->string('status', 16)->nullable();
            $table->string('personal_email')->nullable();
            $table->string('cgms_email')->nullable();
            $table->string('phone', 64)->nullable();
            $table->text('other_contact')->nullable();
            $table->string('address')->nullable();
            $table->string('city')->nullable();
            $table->string('state')->nullable();
            $table->string('postal_code', 32)->nullable();
            $table->string('country')->nullable();
            $table->string('position')->nullable();
            $table->boolean('has_degree')->nullable();
            $table->string('onboarding_level', 32)->nullable();
            $table->string('onboarding_pathway', 32)->nullable();
            $table->timestamp('onboarding_approved_at')->nullable();
            foreach (['ec', 'el_i', 'el_ii', 'el_i_ii', 'it', 'sec', 'ldr'] as $program) {
                $table->boolean('program_'.$program)->default(false);
            }
            foreach (['fc', 'pa', 'oi', 'ri', 'pdi', 'wbi', 'practicum_coordinator', 'associate_director', 'level_director', 'admin'] as $role) {
                $table->boolean('role_'.$role)->default(false);
            }
            $table->text('essay_philosophy')->nullable();
            $table->text('essay_experience')->nullable();
            $table->text('essay_summary')->nullable();
            $table->unsignedBigInteger('version')->default(1);
            $table->timestamps();
            $table->softDeletes();
            $table->index('name');
            $table->index('personal_email');
            $table->index('cgms_email');
        });

        Schema::create('faculty_directory_details', function (Blueprint $table) {
            $table->id();
            $table->foreignId('directory_id')->constrained('faculty_directory')->cascadeOnDelete();
            $table->string('kind', 32);
            $table->text('name')->nullable();
            $table->text('institution')->nullable();
            $table->string('affiliation')->nullable();
            $table->string('program')->nullable();
            $table->string('start_date', 10)->nullable();
            $table->string('end_date', 10)->nullable();
            $table->text('source_date')->nullable();
            $table->boolean('ongoing')->default(false);
            $table->text('activity')->nullable();
            $table->decimal('hours', 8, 1)->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('faculty_directory_sources', function (Blueprint $table) {
            $table->id();
            $table->string('source_key')->unique();
            $table->string('source_label');
            $table->string('state', 16);
            $table->foreignId('directory_id')->nullable()->constrained('faculty_directory')->nullOnDelete();
            $table->text('reason')->nullable();
            $table->json('payload')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->index('state');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('faculty_directory_sources');
        Schema::dropIfExists('faculty_directory_details');
        Schema::dropIfExists('faculty_directory');
        Schema::dropIfExists('faculty_directory_intake_lock');
    }
};
