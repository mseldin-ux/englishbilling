<?php

namespace App\Billing;

use Illuminate\Validation\Rule;

final class StudentFields
{
    public const PRONOUNS = ['he/him', 'she/her', 'they/them', 'ze/zir'];

    public const SCHOOL_TYPES = ['private', 'public', 'charter', 'magnet'];

    public const RECORD_CHECKBOXES = ['self_directed', 'comp_college', 'ec_overview', 'associate', 'auditing', 'alternative_practicum', 'coaching'];

    public const GROUPS = [
        'Learner and contact information' => [
            'hasenrolled' => ['Has enrolled', 'checkbox'],
            'cohort' => ['Cohort', 'text', 255],
            'first_name' => ['First Name', 'text', 255],
            'last_name' => ['Last Name', 'text', 255],
            'middle_name' => ['Middle', 'text', 255],
            'emailaddr' => ['Email', 'text', 255],
            'streetaddress' => ['Address', 'text', 255],
            'city' => ['City', 'text', 255],
            'state' => ['State', 'text', 255],
            'zipcode' => ['Zip', 'text', 15],
            'phone' => ['Phone', 'text', 32],
            'phonelabel' => ['Phone Label', 'text', 255],
            'phone2' => ['Phone 2', 'text', 32],
            'phone2label' => ['Phone 2 Label', 'text', 255],
            'country' => ['Country', 'text', 255],
            'start_date' => ['Start Date', 'date'],
            'graddate' => ['Expected Grad Date', 'date'],
            'graduated' => ['Graduated', 'checkbox'],
            'actualdategrad' => ['Actual Grad Date', 'date'],
            'stcode' => ['Student Type Code', 'text', 8],
            'program_id' => ['Program', 'program'],
            'stid' => ['Student ID', 'text', 32],
            'gender' => ['Gender', 'text', 16],
            'pronouns' => ['Pronouns', 'choice', self::PRONOUNS],
        ],
        'Payment and account information' => [
            'pif' => ['Paid in full', 'checkbox'],
            'pifdate' => ['Date PIF', 'date'],
            'payment_amount_due' => ['Next Pmt $', 'money'],
            'next_due_date' => ['Next Pmt Date', 'date'],
            'invoice_notes' => ['Invoice notes', 'textarea'],
            'invoicenumber' => ['Invoice Reference', 'text', 255],
            'flag' => ['ACCOUNT FLAGGED', 'flag'],
            'archived' => ['Archived', 'checkbox'],
            'pmt_type' => ['Pmt Type', 'text', 255],
            'delivery_method' => ['Private payment notes', 'textarea'],
        ],
        'Status and comments' => [
            'studentcomments' => ['Comments', 'textarea'],
            'inactive' => ['Inactive', 'checkbox'],
            'inactive_date' => ['Inactive date', 'date'],
            'loa' => ['LOA?', 'checkbox'],
            'loa_date' => ['Leave of absence date', 'date'],
            'wd' => ['Withdrew?', 'checkbox'],
            'wd_date' => ['Withdrawal date', 'date'],
            'sus' => ['Suspended?', 'checkbox'],
            'sus_date' => ['Suspended date', 'date'],
            'onextension' => ['On Extension', 'checkbox'],
            'extension_start_date' => ['Extension Start Date', 'date'],
            'in_group' => ['In group', 'checkbox'],
            'group_name' => ['Group name', 'text', 255],
            'ig_name' => ['IG name (Instructional Guide)', 'text', 255],
            'pa_name' => ['PA name (Practicum Advisor)', 'text', 255],
            'transferred' => ['Transferred', 'checkbox'],
        ],
        'Sponsor and notes' => [
            'sponsored' => ['Sponsored', 'checkbox'],
            'school_type' => ['Type of school', 'choice', self::SCHOOL_TYPES],
            'sponsorschool' => ['Sponsor school', 'text', 255],
            'sponsor_contact' => ['Sponsor contact', 'text', 255],
            'sponsor_full_address' => ['Sponsor full address', 'text', 255],
            'sponsor_email' => ['Sponsor email', 'text', 128],
            'sponsor_phone' => ['Sponsor phone', 'text', 64],
            'sponsorship_note' => ['Sponsorship Note', 'textarea'],
            'student_notes' => ['Other Notes', 'textarea'],
        ],
        'Practicum Internship Info' => [
            'school' => ['School', 'text', 255],
            'practicum_address' => ['Practicum address', 'textarea'],
            'practicum_hos_name' => ['HOS name', 'text', 255],
            'practicum_hos_phone' => ['HOS phone number', 'text', 64],
            'practicum_hos_email' => ['HOS email', 'text', 255],
            'practicum_teacher_name' => ['Supervising teacher name', 'text', 255],
            'practicum_teacher_contact' => ['Supervising teacher contact info', 'textarea'],
            'self_directed' => ['Self Directed', 'nullable_boolean'],
            'alternative_practicum' => ['Alternative practicum', 'nullable_boolean'],
            'coaching' => ['Coaching', 'nullable_boolean'],
            'practicum_notes' => ['Practicum notes', 'textarea'],
        ],
    ];

    public const ACCESS_FIELDS = [
        'preferred_name' => ['Preferred Name', 'text', 255],
        'preferred_lang' => ['Preferred Language', 'text', 255],
        'timezone' => ['Time Zone', 'timezone'],
        'previous_mont_exp' => ['Previous Montessori Experience', 'textarea'],
        'maiden_name' => ['Maiden Name', 'text', 255],
        'birth_date' => ['Birthday', 'date'],
        'address_line_2' => ['Address Line 2', 'text', 255],
        'access_status_code' => ['Records Status (Access)', 'access_status'],
        'access_change_date' => ['Access Change Date', 'date'],
        'self_pay' => ['Self Pay', 'nullable_boolean'],
        'combination_payment' => ['Combination Payment', 'nullable_boolean'],
        'comp_college' => ['College degree', 'nullable_boolean'],
        'ec_overview' => ['EC Overview', 'nullable_boolean'],
        'associate' => ['Associate', 'nullable_boolean'],
        'auditing' => ['Auditing', 'nullable_boolean'],
    ];

    public const CHECKBOX_HELP = [
        'hasenrolled' => "Marks an actual enrollee. If unchecked, the learner and their financial activity are excluded from financial users' browse view and existing financial reports.",
        'graduated' => 'Marks the learner as graduated. A learner must be enrolled before being marked graduated.',
        'pif' => 'Marks the learner as paid in full; it does not automatically record a payment.',
        'archived' => 'Hides the learner from normal browse unless archived records are included.',
        'inactive' => 'Marks the learner as inactive. An inactive date is required when saving the detailed record.',
        'loa' => 'Marks the learner as on a leave of absence. Enter the leave date and record leave periods in the Leaves of Absence section.',
        'wd' => 'Marks the learner as withdrawn. A withdrawal date is required when saving the detailed record.',
        'sus' => 'Marks the learner as suspended. A suspension date is required when saving the detailed record.',
        'onextension' => 'Marks the learner as on an extension. An extension start date is required when saving the detailed record.',
        'in_group' => 'Marks the learner as belonging to a group. A group name is required when saving the detailed record.',
        'transferred' => 'Records that the learner has transferred; this checkbox does not itself transfer their record.',
        'sponsored' => 'Marks the learner as sponsored. Sponsor contact and email are required when saving the detailed record.',
        'self_pay' => 'Records that the learner is self-paying; this is independent of the sponsorship and paid-in-full flags.',
        'combination_payment' => 'Records a combination payment arrangement; this is independent of the other payer flags.',
        'self_directed' => 'Checked means the learner does not have a supervising teacher.',
        'comp_college' => 'Checked means the learner has a bachelor’s degree.',
        'ec_overview' => 'Checked means the learner has taken the EC Overview course.',
        'associate' => 'Checked means the learner is in the associate certificate program rather than the full certificate program. Unspecified is treated as No.',
        'auditing' => 'Checked means the learner is taking the program without credit. Unspecified is treated as No.',
        'alternative_practicum' => 'Checked means the learner needs an alternative practicum.',
        'coaching' => 'Checked means the learner needs coaching.',
    ];

    public static function rules(): array
    {
        $rules = [];
        foreach ([...self::GROUPS, self::ACCESS_FIELDS] as $fields) {
            foreach ($fields as $name => $field) {
                $rules[$name] = match ($field[1]) {
                    'date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
                    'datetime' => ['sometimes', 'nullable', 'date_format:Y-m-d\TH:i,Y-m-d\TH:i:s,Y-m-d\TH:i:s.u'],
                    'checkbox', 'nullable_boolean' => ['sometimes', 'nullable', 'boolean'],
                    'access_status' => ['sometimes', 'nullable', 'integer', 'exists:student_access_statuses,id'],
                    'money' => ['sometimes', 'nullable', ...BillingRules::money()],
                    'program' => ['sometimes', 'nullable', 'integer', 'exists:programs,id'],
                    'flag' => ['sometimes', 'nullable', 'integer', 'between:0,65535'],
                    'choice' => ['sometimes', 'nullable', 'string', Rule::in($field[2])],
                    'timezone' => ['sometimes', 'nullable', 'string', Rule::in(\DateTimeZone::listIdentifiers())],
                    default => ['sometimes', 'nullable', 'string', 'max:'.($field[2] ?? 65535)],
                };
            }
        }
        $rules['hasenrolled'] = ['sometimes', 'required', 'boolean'];

        return $rules;
    }

    public static function copySponsorToPracticum(array $data): array
    {
        if (! empty($data['sponsor_same_as_practicum'])) {
            foreach (['school' => 'sponsorschool', 'practicum_address' => 'sponsor_full_address',
                'practicum_hos_name' => 'sponsor_contact', 'practicum_hos_phone' => 'sponsor_phone',
                'practicum_hos_email' => 'sponsor_email'] as $target => $source) {
                $data[$target] = $data[$source] ?? null;
            }
        }
        unset($data['sponsor_same_as_practicum']);

        return $data;
    }
}
