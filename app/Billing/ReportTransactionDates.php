<?php

namespace App\Billing;

use Illuminate\Database\Query\Builder;

final class ReportTransactionDates
{
    public static function requireOurDate(Builder $query, string $dateColumn = 'processeddate', string $idColumn = 'id',
        ?ReportErrors $errors = null, ?string $amountColumn = null, ?array $amountTypes = null): void
    {
        $checkImmediately = $errors === null;
        $errors ??= new ReportErrors;
        $columns = $amountColumn === null ? [$idColumn] : [$idColumn, "$amountColumn as report_amount"];
        if ($amountTypes !== null) {
            $columns[] = 'transactiontype as report_type';
        }
        foreach ((clone $query)->reorder()->select($columns)->whereNull($dateColumn)->cursor() as $row) {
            $errors->add('report', "Transaction {$row->id} has no Our Date. Correct it before generating this dated report.");
            if ($amountColumn !== null && $row->report_amount === null
                && ($amountTypes === null || in_array(strtolower($row->report_type ?? ''), $amountTypes, true))) {
                $errors->add('report', "Transaction {$row->id} has a missing amount. Correct it before generating this report.");
            }
        }
        if ($checkImmediately) {
            $errors->check();
        }
    }
}
