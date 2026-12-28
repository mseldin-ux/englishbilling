<?php

namespace App\Billing;

use Illuminate\Validation\Rule;

final class EducationFields
{
    public const PRACTICUM_GROUP = 'Practicum Information';

    public const EDUCATION_LEVELS = [
        'High school/GED', 'Some college', 'Associate degree', "Bachelor's degree",
        "Master's degree", 'Doctoral degree', 'Other',
    ];

    public const PRACTICUM_TYPES = ['Supervised', 'Self-Directed', 'Self-Directed with a Lead', 'Other'];

    public static function groups(): array
    {
        return [
            'Adult Learner Profile' => [
                'first_name' => self::field('student', 'First Name', 'text', 255),
                'last_name' => self::field('student', 'Last Name', 'text', 255),
                'preferred_name' => self::field('student', 'Preferred Name', 'text', 255),
                'id' => self::field('display', 'Student ID', 'primary_key'),
                'emailaddr' => self::field('student', 'Email Address', 'text', 255),
                'phone' => self::field('student', 'Phone Number', 'text', 32),
                'streetaddress' => self::field('student', 'Mailing Address', 'text', 255),
                'address_line_2' => self::field('student', 'Address Line 2', 'text', 255),
                'city' => self::field('student', 'City', 'text', 255),
                'zipcode' => self::field('student', 'Postal Code', 'text', 15),
                'state' => self::field('student', 'State/Province', 'text', 255),
                'country' => self::field('student', 'Country', 'text', 255),
                'timezone' => self::field('student', 'Time Zone', 'timezone'),
                'preferred_lang' => self::field('student', 'Preferred Language', 'text', 255),
                'highest_level_education' => self::field('education', 'Highest Level of Education', 'choice', self::EDUCATION_LEVELS),
                'previous_mont_exp' => self::field('student', 'Previous Montessori Experience', 'textarea'),
                'pronouns' => self::field('student', 'Preferred Pronouns', 'choice', StudentFields::PRONOUNS),
            ],
            'Enrollment Information' => [
                'program_id' => self::field('student', 'Certification Program', 'program'),
                'cohort' => self::field('student', 'Cohort', 'text', 255),
                'start_date' => self::field('student', 'Start Date', 'date'),
                'graddate' => self::field('student', 'Grad Date', 'date'),
                'actualdategrad' => self::field('student', 'Actual Graduation Date', 'date'),
                'sponsorschool' => self::field('student', 'Sponsoring School/Organization', 'text', 255),
                'sponsor_contact' => self::field('student', 'Head of School Name', 'text', 255),
                'sponsor_email' => self::field('student', 'Head of School Email', 'text', 128),
                'flag' => self::field('display', 'Account Flag', 'flag'),
                'enrollment_agreement_received' => self::field('education', 'Enrollment Agreement Received', 'checkbox'),
            ],
            'CGMS Support Team' => [
                'ig_name' => self::field('student', 'Instructional Guide (IG)', 'text', 255),
                'pa_name' => self::field('student', 'Practicum Advisor', 'text', 255),
                'field_consultant' => self::field('education', 'Field Consultant (FC)', 'text', 255),
                'extension_instructional_guide' => self::field('education', 'Extension Instructional Guide', 'text', 255),
                'cgms_coach' => self::field('education', 'CGMS Coach', 'text', 255),
                'history_of_support_team_changes' => self::field('education', 'History of Support Team Changes', 'textarea'),
            ],
            self::PRACTICUM_GROUP => [
                'practicum_packet_received' => self::field('education', 'Practicum Packet Received', 'checkbox'),
                'practicum_start_date' => self::field('education', 'Practicum Start Date', 'date'),
                'anticipated_practicum_completion_date' => self::field('education', 'Anticipated Practicum Completion Date', 'date'),
                'actual_practicum_completion_date' => self::field('education', 'Actual Practicum Completion Date', 'date'),
                'practicum_type' => self::field('education', 'Practicum Type', 'choice', self::PRACTICUM_TYPES),
                'practicum_type_other' => self::field('education', 'Other Practicum Type', 'text', 255),
                'school' => self::field('student', 'Practicum Site Name', 'text', 255),
                'practicum_address' => self::field('student', 'Practicum Site Address', 'textarea'),
                'practicum_hos_name' => self::field('student', 'Practicum Head of School Name', 'text', 255),
                'practicum_hos_phone' => self::field('student', 'Head of School Phone', 'text', 64),
                'practicum_hos_email' => self::field('student', 'Head of School Email', 'text', 255),
                'practicum_teacher_name' => self::field('student', 'Supervising Teacher Name', 'text', 255),
                'practicum_teacher_contact' => self::field('student', 'Supervising Teacher Contact Info', 'textarea'),
                'supervising_teacher_credentials' => self::field('education', 'Supervising Teacher Credentials', 'text', 128),
                'classroom_age_range' => self::field('education', 'Classroom Age Range', 'text', 255),
                'age_counts' => self::field('age_counts', 'Number of Children Enrolled by Age', 'repeater'),
                'weekly_practicum_hours' => self::field('education', 'Weekly Practicum Hours', 'text', 255),
                'alternative_practicum' => self::field('student', 'Alternate Practicum Plan Required', 'checkbox'),
                'practicum_site_change_history' => self::field('education', 'Practicum Site Change History', 'textarea'),
            ],
        ];
    }

    public static function studentFieldNames(): array
    {
        return self::namesFor('student');
    }

    public static function educationFieldNames(): array
    {
        return self::namesFor('education');
    }

    public static function practicumFieldNames(): array
    {
        return array_keys(self::groups()[self::PRACTICUM_GROUP]);
    }

    public static function studentRules(): array
    {
        return array_intersect_key(StudentFields::rules(), array_flip(self::studentFieldNames()));
    }

    public static function educationRules(): array
    {
        $rules = [];
        foreach (self::groups() as $fields) {
            foreach ($fields as $name => $field) {
                if ($field['source'] !== 'education') {
                    continue;
                }
                $rules[$name] = match ($field['type']) {
                    'date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
                    'checkbox' => ['sometimes', 'nullable', 'boolean'],
                    'choice' => ['sometimes', 'nullable', 'string', Rule::in($field['options'])],
                    'textarea' => ['sometimes', 'nullable', 'string', 'max:65535'],
                    default => ['sometimes', 'nullable', 'string', 'max:'.($field['max'] ?? 65535)],
                };
            }
        }
        $rules['practicum_type_other'] = ['nullable', 'string', 'max:255', 'required_if:practicum_type,Other'];

        return $rules;
    }

    private static function namesFor(string $source): array
    {
        $names = [];
        foreach (self::groups() as $fields) {
            foreach ($fields as $name => $field) {
                if ($field['source'] === $source) {
                    $names[] = $name;
                }
            }
        }

        return $names;
    }

    private static function field(string $source, string $label, string $type, int|array|null $options = null): array
    {
        return ['source' => $source, 'label' => $label, 'type' => $type,
            ...($type === 'choice' ? ['options' => $options] : []),
            ...(is_int($options) ? ['max' => $options] : [])];
    }
}
