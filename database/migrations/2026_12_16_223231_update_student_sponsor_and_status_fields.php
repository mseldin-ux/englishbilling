<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('students')->whereNotNull('access_change_date')
            ->update(['access_change_date' => DB::raw('DATE(access_change_date)')]);
        Schema::table('students', function (Blueprint $table) {
            $table->string('sponsorschool')->nullable();
            $table->date('access_change_date')->nullable()->change();
            $table->text('delivery_method')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->dropColumn('sponsorschool');
            $table->dateTime('access_change_date', 6)->nullable()->change();
        });
    }
};
