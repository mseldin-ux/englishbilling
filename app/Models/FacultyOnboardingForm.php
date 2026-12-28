<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FacultyOnboardingForm extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['data' => 'array'];
    }
}
