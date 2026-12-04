<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workflow_file_cleanup', function (Blueprint $table) {
            $table->unsignedBigInteger('run_id')->primary();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workflow_file_cleanup');
    }
};
