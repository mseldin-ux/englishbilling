<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('email_templates', fn (Blueprint $table) => $table->string('invoice_name', 120)->nullable());
        $existing = DB::table('email_templates')->where('key', 'invoice-email')->first();
        if ($existing) {
            DB::table('email_templates')->where('id', $existing->id)->update(['invoice_name' => 'Default invoice']);
        } else {
            DB::table('email_templates')->insert([
                'key' => 'invoice-email', 'invoice_name' => 'Default invoice', 'subject' => 'Invoice {invoice_id}',
                'body' => "Dear {learner_first_name},\n\nPlease find your invoice attached.\n\nKind regards,\n{sender_name}",
                'is_html' => false, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Invoice template names and additional templates cannot be safely rolled back.');
    }
};
