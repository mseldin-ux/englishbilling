<?php

namespace App\Billing;

use Illuminate\Validation\ValidationException;

final class ReportErrors
{
    private array $messages = [];

    public function add(string $field, string $message): void
    {
        $this->messages[$field][$message] = $message;
    }

    public function collect(ValidationException $exception): void
    {
        foreach ($exception->errors() as $field => $messages) {
            foreach ($messages as $message) {
                $this->add($field, $message);
            }
        }
    }

    public function allocations(array $transactions): array
    {
        try {
            return EnrollmentAccounting::expandAllocations($transactions);
        } catch (ValidationException $exception) {
            $this->collect($exception);
            $expanded = [];
            foreach ($transactions as $transaction) {
                try {
                    array_push($expanded, ...EnrollmentAccounting::expandAllocations([$transaction]));
                } catch (ValidationException $invalid) {
                    $this->collect($invalid);
                }
            }

            return $expanded;
        }
    }

    public function check(): void
    {
        if ($this->messages !== []) {
            throw ValidationException::withMessages(array_map('array_values', $this->messages));
        }
    }
}
