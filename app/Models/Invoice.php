<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Invoice extends BillingModel
{
    public const METADATA_COLUMNS = ['id', 'student_id', 'datesent', 'nextdate', 'amount', 'notes',
        'invoicereference', 'batchid', 'user_sent', 'urgent_message', 'enrollment_id', 'stage_enrollment_id', 'emailed_at', 'pdf_name'];

    protected $table = 'invoices';

    protected $hidden = ['invoice_file'];

    public function identifier(Student $student): string
    {
        return $this->id.'-'.$student->id.($student->sponsored ? '-SS' : '');
    }

    public function storedPdfName(): string
    {
        $date = $this->datesent?->format('m-d-Y') ?? now()->format('m-d-Y');

        return 'Invoice-'.$this->student_id.'-'.$date.'.pdf';
    }

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'datesent' => 'immutable_datetime', 'nextdate' => 'immutable_datetime',
            'emailed_at' => 'immutable_datetime'];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(StudentTransaction::class);
    }
}
