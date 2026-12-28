<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class FacultyDirectory extends Model
{
    use SoftDeletes;

    public const PROGRAMS = [
        'ec' => 'Early Childhood (Primary)', 'el_i' => 'Lower Elementary',
        'el_ii' => 'Upper Elementary', 'el_i_ii' => 'Combined Elementary',
        'it' => 'Infant/Toddler', 'sec' => 'Secondary', 'ldr' => 'School Leadership',
    ];

    public const ROLES = [
        'fc' => 'Field Consultant', 'pa' => 'Practicum Advisor', 'oi' => 'Online Instructor',
        'ri' => 'Residential Instructor', 'pdi' => 'Professional Development Instructor',
        'wbi' => 'Webinar Instructor', 'practicum_coordinator' => 'Practicum Coordinator',
        'associate_director' => 'Associate Director', 'level_director' => 'Level Director',
        'admin' => 'Administration',
    ];

    protected $table = 'faculty_directory';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        $casts = ['has_degree' => 'boolean', 'onboarding_approved_at' => 'immutable_datetime'];
        foreach (array_keys(self::PROGRAMS) as $key) {
            $casts['program_'.$key] = 'boolean';
        }
        foreach (array_keys(self::ROLES) as $key) {
            $casts['role_'.$key] = 'boolean';
        }

        return $casts;
    }

    public function details(): HasMany
    {
        return $this->hasMany(FacultyDirectoryDetail::class, 'directory_id');
    }

    public function sources(): HasMany
    {
        return $this->hasMany(FacultyDirectorySource::class, 'directory_id');
    }
}
