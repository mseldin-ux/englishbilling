<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class FacultyDirectoryDetail extends Model
{
    use SoftDeletes;

    public const KINDS = [
        'degree' => 'College degree', 'credential' => 'Montessori credential',
        'child_experience' => 'Experience teaching children',
        'adult_experience' => 'Experience teaching adults', 'professional_development' => 'Professional development',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['ongoing' => 'boolean', 'hours' => 'decimal:1'];
    }

    public function directory(): BelongsTo
    {
        return $this->belongsTo(FacultyDirectory::class, 'directory_id');
    }
}
