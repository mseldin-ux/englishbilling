<?php

namespace App\Billing;

use App\Models\Student;

final class RecordsFields
{
    public static function fields(): array
    {
        $existing = array_merge(...array_values(StudentFields::GROUPS));
        $names = array_merge(...array_values(self::GROUP_NAMES));
        $fields = array_intersect_key([...$existing, ...StudentFields::ACCESS_FIELDS], array_flip($names));
        $fields['sponsored'] = ['School Sponsored', 'nullable_boolean'];
        $fields['hasenrolled'] = ['Has enrolled', 'nullable_boolean'];

        return array_replace(array_fill_keys($names, []), $fields);
    }

    private const GROUP_NAMES = [
        'Learner and contact information' => ['hasenrolled', 'first_name', 'middle_name', 'last_name', 'maiden_name',
            'cohort', 'birth_date', 'gender', 'pronouns', 'streetaddress', 'address_line_2', 'city', 'state',
            'zipcode', 'country', 'phone', 'phonelabel', 'phone2', 'phone2label', 'emailaddr'],
        'Program and status' => ['access_status_code', 'access_change_date', 'start_date', 'graddate', 'actualdategrad', 'program_id',
            'comp_college', 'ec_overview', 'associate', 'auditing', 'group_name', 'ig_name', 'pa_name'],
        'Sponsor and payment information' => ['sponsored', 'self_pay', 'combination_payment', 'school_type',
            'sponsorschool', 'sponsor_contact', 'sponsor_full_address', 'sponsor_phone', 'sponsor_email'],
        'Practicum Internship Info' => ['school', 'practicum_address', 'practicum_hos_name', 'practicum_hos_phone',
            'practicum_hos_email', 'practicum_teacher_name', 'practicum_teacher_contact', 'self_directed',
            'alternative_practicum', 'coaching', 'practicum_notes'],
    ];

    private const FORM_ONLY_FIELDS = ['preferred_name', 'preferred_lang', 'timezone', 'previous_mont_exp'];

    public static function formFields(): array
    {
        return array_replace(self::fields(), array_intersect_key(
            StudentFields::ACCESS_FIELDS,
            array_flip(self::FORM_ONLY_FIELDS),
        ));
    }

    public static function groups(): array
    {
        $fields = self::formFields();
        $groups = array_map(fn ($names) => array_intersect_key($fields, array_flip($names)), self::GROUP_NAMES);
        $groups['Learner and contact information'] = array_replace(
            $groups['Learner and contact information'],
            array_intersect_key($fields, array_flip(self::FORM_ONLY_FIELDS)),
        );

        return $groups;
    }

    public static function values(Student $student, ?array $fields = null): array
    {
        $values = [];
        foreach ($fields ?? self::fields() as $name => $field) {
            $raw = $student->getRawOriginal($name);
            $values[$name] = match ($field[1]) {
                'datetime' => $raw ? str_replace(' ', 'T', substr($raw, 0, 19)) : null,
                'date' => $raw ? substr($raw, 0, 10) : null,
                default => $raw,
            };
        }

        return $values;
    }
}
