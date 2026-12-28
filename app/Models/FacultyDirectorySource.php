<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FacultyDirectorySource extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'resolved_at' => 'immutable_datetime'];
    }
}
