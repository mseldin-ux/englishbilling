<?php

namespace App\Billing;

use App\Models\Student;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Fluent;
use Illuminate\Validation\Rule;

final class StudentSearch
{
    public const STATUSES = ['active', 'extension', 'grad', 'ingroup', 'loa', 'open',
        'pif', 'spon', 'sus', 'wd', 'flag'];

    public static function rules(): array
    {
        return [
            'query' => ['nullable', 'string', 'max:255'],
            'invoice_search' => ['sometimes', 'boolean'],
            'invoice_number' => ['nullable', 'integer', 'min:1'],
            'invoice_sent_from' => ['nullable', 'date_format:Y-m-d'],
            'invoice_sent_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:invoice_sent_from'],
            'invoice_due_from' => ['nullable', 'date_format:Y-m-d'],
            'invoice_due_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:invoice_due_from'],
            'invoice_amount_min' => ['nullable', 'numeric', ...BillingRules::money()],
            'invoice_amount_max' => ['nullable', 'numeric', ...BillingRules::money(),
                Rule::when(fn (Fluent $input) => $input->invoice_amount_min !== null && $input->invoice_amount_min !== '', ['gte:invoice_amount_min'])],
            'transaction_search' => ['sometimes', 'boolean'],
            'transaction_number' => ['nullable', 'integer', 'min:1'],
            'transaction_invoice' => ['nullable', 'integer', 'min:1'],
            'transaction_search_type' => ['nullable', 'string', 'max:255'],
            'transaction_date_from' => ['nullable', 'date_format:Y-m-d'],
            'transaction_date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:transaction_date_from'],
            'transaction_processed_from' => ['nullable', 'date_format:Y-m-d'],
            'transaction_processed_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:transaction_processed_from'],
            'transaction_amount_min' => ['nullable', 'numeric', ...BillingRules::money()],
            'transaction_amount_max' => ['nullable', 'numeric', ...BillingRules::money(),
                Rule::when(fn (Fluent $input) => $input->transaction_amount_min !== null && $input->transaction_amount_min !== '', ['gte:transaction_amount_min'])],
            'showall' => ['sometimes', 'boolean'],
            'include_unenrolled' => ['sometimes', 'boolean'],
            'graduation_date' => ['nullable', 'date_format:Y-m-d'],
            'past_due_start' => ['nullable', 'date_format:Y-m-d'],
            'past_due_end' => ['nullable', 'date_format:Y-m-d'],
            'payment_type' => ['nullable', 'string', 'max:255'],
            'transaction_type' => ['nullable', 'string', 'max:255'],
            'cohort' => ['nullable', 'string', 'max:255'],
            'ig_name' => ['nullable', 'string', 'max:255'],
            'pa_name' => ['nullable', 'string', 'max:255'],
            'school_type' => ['nullable', Rule::in([...StudentFields::SCHOOL_TYPES, 'unknown'])],
            'comp_college' => ['nullable', 'in:0,1,unknown'],
            'self_directed' => ['nullable', 'in:0,1,unknown'],
            'sponsored' => ['nullable', 'in:0,1,unknown'],
            'program_id' => ['nullable', 'integer', 'exists:programs,id'],
            'stage' => ['nullable', 'integer', 'between:1,3'],
            'start_from' => ['nullable', 'date_format:Y-m-d'],
            'start_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_from'],
            'stage_start_from' => ['nullable', 'date_format:Y-m-d'],
            'stage_start_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:stage_start_from'],
            'statuses' => ['sometimes', 'array'],
            'statuses.*' => ['in:'.implode(',', self::STATUSES)],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    public static function query(array $filters): Builder
    {
        $query = Student::query();
        if (! empty($filters['invoice_search'])) {
            return $query->whereHas('invoices', function (Builder $invoices) use ($filters) {
                if (! empty($filters['invoice_number'])) {
                    $invoices->where('id', $filters['invoice_number']);
                }
                foreach (['invoice_sent_from' => ['datesent', '>='], 'invoice_sent_to' => ['datesent', '<='],
                    'invoice_due_from' => ['nextdate', '>='], 'invoice_due_to' => ['nextdate', '<=']] as $input => [$field, $operator]) {
                    if (! empty($filters[$input])) {
                        $invoices->whereDate($field, $operator, $filters[$input]);
                    }
                }
                foreach (['invoice_amount_min' => '>=', 'invoice_amount_max' => '<='] as $input => $operator) {
                    if (isset($filters[$input]) && $filters[$input] !== '') {
                        $invoices->where('amount', $operator, $filters[$input]);
                    }
                }
            });
        }
        if (! empty($filters['transaction_search'])) {
            return $query->whereHas('transactions', function (Builder $transactions) use ($filters) {
                foreach (['transaction_number' => 'id', 'transaction_invoice' => 'invoice_id'] as $input => $field) {
                    if (! empty($filters[$input])) {
                        $transactions->where($field, $filters[$input]);
                    }
                }
                if (! empty($filters['transaction_search_type'])) {
                    $transactions->where('transactiontype', 'like', '%'.$filters['transaction_search_type'].'%');
                }
                foreach (['transaction_date_from' => ['transactiondate', '>='], 'transaction_date_to' => ['transactiondate', '<='],
                    'transaction_processed_from' => ['processeddate', '>='], 'transaction_processed_to' => ['processeddate', '<=']] as $input => [$field, $operator]) {
                    if (! empty($filters[$input])) {
                        $transactions->whereDate($field, $operator, $filters[$input]);
                    }
                }
                foreach (['transaction_amount_min' => '>=', 'transaction_amount_max' => '<='] as $input => $operator) {
                    if (isset($filters[$input]) && $filters[$input] !== '') {
                        $transactions->where('transactionamount', $operator, $filters[$input]);
                    }
                }
            });
        }
        if (empty($filters['include_unenrolled'])) {
            $term = trim((string) ($filters['query'] ?? ''));
            $query->where(function (Builder $q) use ($term) {
                $q->where('hasenrolled', true);
                if ($term !== '') {
                    if (ctype_digit($term)) {
                        $q->orWhere('id', $term);
                    } else {
                        $q->orWhere(fn (Builder $names) => self::nameSearch($names, $term));
                    }
                }
            });
        }
        $stageFilter = fn ($q) => $q
            ->when(! empty($filters['stage']), fn ($q) => $q->where('stage', $filters['stage']))
            ->when(! empty($filters['start_from']), fn ($q) => $q->whereDate('started_on', '>=', $filters['start_from']))
            ->when(! empty($filters['start_to']), fn ($q) => $q->whereDate('started_on', '<=', $filters['start_to']))
            ->when(! empty($filters['stage_start_from']), fn ($q) => $q->whereDate('started_on', '>=', $filters['stage_start_from']))
            ->when(! empty($filters['stage_start_to']), fn ($q) => $q->whereDate('started_on', '<=', $filters['stage_start_to']));
        $hasStage = ! empty($filters['stage']) || ! empty($filters['stage_start_from']) || ! empty($filters['stage_start_to']);
        if (! empty($filters['program_id']) || $hasStage || ! empty($filters['start_from']) || ! empty($filters['start_to'])) {
            $query->where(function (Builder $matches) use ($filters, $hasStage, $stageFilter) {
                if (! $hasStage) {
                    $matches->where(function (Builder $legacy) use ($filters) {
                        $legacy->whereNull('current_enrollment_id')
                            ->when(! empty($filters['program_id']), fn ($q) => $q->where('program_id', $filters['program_id']))
                            ->when(! empty($filters['start_from']), fn ($q) => $q->whereDate('start_date', '>=', $filters['start_from']))
                            ->when(! empty($filters['start_to']), fn ($q) => $q->whereDate('start_date', '<=', $filters['start_to']));
                    });
                }
                $matches->orWhereHas('enrollments', function (Builder $enrollments) use ($filters, $hasStage, $stageFilter) {
                    $enrollments->when(! empty($filters['program_id']), fn ($q) => $q->where(fn ($q) => $q
                        ->where('program_id', $filters['program_id'])
                        ->orWhereHas('stages', fn ($q) => $stageFilter($q)->where('program_id', $filters['program_id']))));
                    if ($hasStage) {
                        $enrollments->whereHas('stages', $stageFilter);
                    }
                    if (! $hasStage && (! empty($filters['start_from']) || ! empty($filters['start_to']))) {
                        $dateFilter = fn ($q) => $q
                            ->when(! empty($filters['start_from']), fn ($q) => $q->whereDate('started_on', '>=', $filters['start_from']))
                            ->when(! empty($filters['start_to']), fn ($q) => $q->whereDate('started_on', '<=', $filters['start_to']));
                        $enrollments->where(fn ($q) => $dateFilter($q)->orWhereHas('stages', $dateFilter));
                    }
                });
            });
        }
        if (empty($filters['showall'])) {
            $query->where(fn (Builder $q) => $q->where('archived', false)->orWhereNull('archived'));
        }
        if (isset($filters['query']) && $filters['query'] !== '') {
            $term = $filters['query'];
            if (ctype_digit($term)) {
                $query->where('id', $term);
            } else {
                $query->where(function (Builder $q) use ($term) {
                    $q->where(fn (Builder $names) => self::nameSearch($names, $term));
                    foreach (['first_name', 'last_name', 'city', 'state', 'country',
                        'school', 'studentcomments', 'student_notes', 'emailaddr'] as $field) {
                        $q->orWhere($field, 'like', '%'.$term.'%');
                    }
                });
            }
        }
        foreach (['payment_type' => 'pmt_type', 'cohort' => 'cohort'] as $input => $field) {
            if (! empty($filters[$input])) {
                $query->where($field, 'like', '%'.$filters[$input].'%');
            }
        }
        foreach (['ig_name', 'pa_name'] as $field) {
            if (($filters[$field] ?? '') !== '') {
                $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($filters[$field]));
                $query->whereRaw("LOWER(CAST({$field} AS CHAR)) LIKE ? ESCAPE '!'", ['%'.$escaped.'%']);
            }
        }
        foreach (['comp_college', 'self_directed', 'sponsored'] as $field) {
            if (($filters[$field] ?? '') !== '') {
                if ($field === 'sponsored' && $filters[$field] === '0') {
                    $query->where(fn ($q) => $q->where('sponsored', false)->orWhereNull('sponsored'));
                } elseif ($filters[$field] === 'unknown') {
                    $query->whereNull($field);
                } else {
                    $query->where($field, $filters[$field]);
                }
            }
        }
        if (($filters['school_type'] ?? '') !== '') {
            $filters['school_type'] === 'unknown'
                ? $query->where(fn ($q) => $q->whereNull('school_type')->orWhere('school_type', ''))
                : $query->where('school_type', $filters['school_type']);
        }
        if (! empty($filters['graduation_date'])) {
            $query->whereDate('graddate', $filters['graduation_date']);
        }
        foreach (['past_due_start' => '>=', 'past_due_end' => '<='] as $input => $operator) {
            if (! empty($filters[$input])) {
                $query->whereDate('next_due_date', $operator, $filters[$input]);
            }
        }
        if (isset($filters['transaction_type']) && $filters['transaction_type'] !== '') {
            $type = $filters['transaction_type'];
            if ($type === '0') {
                $query->where(fn (Builder $q) => $q->whereDoesntHave('transactions')
                    ->orWhereHas('transactions', fn (Builder $t) => $t->whereNull('transactiontype')->orWhere('transactiontype', '')));
            } else {
                $query->whereHas('transactions', fn (Builder $q) => $q->where('transactiontype', 'like', '%'.$type.'%'));
            }
        }
        $flags = ['extension' => 'onextension', 'grad' => 'graduated', 'ingroup' => 'in_group',
            'loa' => 'loa', 'pif' => 'pif', 'spon' => 'sponsored', 'sus' => 'sus', 'wd' => 'wd'];
        foreach ($filters['statuses'] ?? [] as $status) {
            if ($status === 'active') {
                foreach (['inactive', 'loa', 'wd', 'sus', 'graduated'] as $field) {
                    $query->where($field, false);
                }
            } elseif ($status === 'open') {
                $query->where('pif', false);
            } elseif ($status === 'flag') {
                $query->where('flag', '>', 1);
            } else {
                $query->where($flags[$status], true);
            }
        }

        return $query;
    }

    private static function nameSearch(Builder $query, string $term): void
    {
        foreach (preg_split('/\s+/', trim($term), -1, PREG_SPLIT_NO_EMPTY) as $part) {
            $query->where(fn (Builder $names) => $names->where('first_name', 'like', '%'.$part.'%')
                ->orWhere('middle_name', 'like', '%'.$part.'%')
                ->orWhere('last_name', 'like', '%'.$part.'%'));
        }
    }
}
