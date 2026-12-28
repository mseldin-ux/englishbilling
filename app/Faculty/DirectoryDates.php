<?php

namespace App\Faculty;

use Carbon\CarbonImmutable;

class DirectoryDates
{
    public static function parse(?string $value, bool $excelDate = false): array
    {
        $value = trim((string) $value);
        if ($value === '') {
            return ['start_date' => null, 'end_date' => null, 'source_date' => null, 'ongoing' => false];
        }
        $source = $value;
        if ($excelDate && is_numeric($value)) {
            $date = CarbonImmutable::create(1899, 12, 30)->addDays((int) $value);

            return ['start_date' => $date->format('Y-m'), 'end_date' => null, 'source_date' => $source, 'ongoing' => false];
        }
        if (preg_match('/^(\d{4})(\s*[-–—]\s*)(\d{2})$/u', $value, $match)
            && ((int) $match[3] > 12 || preg_match('/\s/', $match[2]))) {
            $start = (int) $match[1];
            $end = intdiv($start, 100) * 100 + (int) $match[3];
            if ($end < $start) {
                $end += 100;
            }

            return ['start_date' => (string) $start, 'end_date' => (string) $end, 'source_date' => $source, 'ongoing' => false];
        }
        if (preg_match('/^\d{4}(?:-\d{2}(?:-\d{2})?)?$/', $value)) {
            return ['start_date' => $value, 'end_date' => null, 'source_date' => $source, 'ongoing' => false];
        }
        if (preg_match('/^(\d{4})\.0+$/', $value, $match)) {
            return ['start_date' => $match[1], 'end_date' => null, 'source_date' => $source, 'ongoing' => false];
        }
        preg_match_all('/(?<!\d)(?:19|20)\d{2}(?!\d)/', $value, $matches);
        $years = array_unique($matches[0]);
        sort($years);

        return [
            'start_date' => $years[0] ?? null,
            'end_date' => count($years) > 1 ? end($years) : null,
            'source_date' => $source,
            'ongoing' => (bool) preg_match('/\b(?:present|current|ongoing|p)\b/i', $value),
        ];
    }
}
