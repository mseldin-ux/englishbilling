<?php

namespace App\Faculty;

use RuntimeException;

class DirectoryWorkbookImport
{
    public function __construct(private DirectoryWorkbook $workbook, private DirectoryIntake $intake) {}

    public function import(string $directoryPath, string $chartPath): array
    {
        $directory = $this->workbook->read($directoryPath);
        $chart = $this->workbook->read($chartPath);
        foreach (['Faculty Data'] as $name) {
            if (! isset($directory[$name])) {
                throw new RuntimeException("The directory workbook is missing the {$name} worksheet.");
            }
        }
        foreach (['ACTIVE - EC Faculty', 'INACTIVE EC Faculty'] as $name) {
            if (! isset($chart[$name])) {
                throw new RuntimeException("The chart workbook is missing the {$name} worksheet.");
            }
        }
        $this->validateDirectoryHeader($directory['Faculty Data']['rows'][1] ?? []);
        $this->validateChartHeaders($chart);
        $totals = ['completed' => 0, 'pending' => 0];
        $directoryHash = hash_file('sha256', $directoryPath);
        $chartHash = hash_file('sha256', $chartPath);
        if ($directoryHash === false || $chartHash === false) {
            throw new RuntimeException('Unable to hash an input workbook.');
        }
        foreach ($directory['Faculty Data']['rows'] as $number => $row) {
            if ($number === 1 || ! $this->hasData($row)) {
                continue;
            }
            $payload = $this->directoryRow($row);
            $status = $payload['person']['status'];
            $reason = empty($payload['person']['name']) ? 'The directory row has no name.'
                : (mb_strlen($payload['person']['name']) > 255 ? 'The name needs to be shortened before import.'
                    : ($status === null ? 'The directory row has no recognized status.' : null));
            $source = $this->intake->receive("workbook:{$directoryHash}:Faculty Data:{$number}", "Faculty Data, row {$number}", $payload, $reason);
            $totals[$source->state]++;
        }
        foreach (['ACTIVE - EC Faculty' => 'active', 'INACTIVE EC Faculty' => 'inactive'] as $sheet => $status) {
            $groups = $this->chartGroups($chart[$sheet], $status, $sheet === 'ACTIVE - EC Faculty' ? 2 : 1);
            foreach ($groups as $group) {
                $row = $group['row'];
                $source = $this->intake->receive("workbook:{$chartHash}:{$sheet}:{$row}", "{$sheet}, row {$row}", $group['payload'], $group['reason']);
                $totals[$source->state]++;
            }
        }

        return $totals;
    }

    private function directoryRow(array $row): array
    {
        $get = fn (string $column) => $this->value($row, $column);
        $status = strtolower(trim($get('A')));
        $person = [
            'name' => $get('B') ?: null,
            'status' => in_array($status, ['active', 'inactive'], true) ? $status : null,
            'phone' => $get('K') ?: null, 'personal_email' => $get('L') ?: null, 'cgms_email' => $get('M') ?: null,
            'address' => $get('N') ?: null, 'city' => $get('O') ?: null, 'state' => $get('P') ?: null,
            'postal_code' => $get('Q') ?: null, 'country' => $get('R') ?: null,
        ];
        foreach (['C' => 'ec', 'D' => 'el_i', 'E' => 'el_ii', 'F' => 'el_i_ii', 'G' => 'it', 'H' => 'sec', 'I' => 'ldr'] as $column => $key) {
            $person['program_'.$key] = $this->checkbox($row, $column);
        }
        foreach (['S' => 'fc', 'T' => 'pa', 'U' => 'oi', 'V' => 'ri', 'W' => 'pdi', 'X' => 'wbi',
            'Y' => 'practicum_coordinator', 'Z' => 'associate_director', 'AA' => 'level_director', 'AB' => 'admin'] as $column => $key) {
            $person['role_'.$key] = $this->checkbox($row, $column);
        }
        $education = $get('J');
        $details = $education !== '' && strcasecmp(trim($education), 'portfolio on file') !== 0
            ? [['kind' => 'degree', 'name' => $education]] : [];

        return ['person' => $person, 'details' => $details];
    }

    private function chartGroups(array $sheet, string $status, int $headerRows): array
    {
        $groups = [];
        $current = null;
        foreach ($sheet['rows'] as $number => $row) {
            if ($number <= $headerRows || ! $this->hasData($row)) {
                continue;
            }
            $nameAndRole = $this->value($row, 'A');
            if ($nameAndRole !== '') {
                if ($current !== null) {
                    $groups[] = $current;
                }
                $firstLine = trim(preg_split('/\R/', $nameAndRole)[0]);
                $parts = preg_split('/\s{2,}|\s+-\s+/', $firstLine, 2);
                $name = DirectoryIntake::withoutTrailingSeparator(trim($parts[0]));
                $current = [
                    'row' => $number,
                    'payload' => ['person' => ['name' => $name ?: null, 'source_name_and_role' => $nameAndRole, 'status' => $status], 'details' => []],
                    'reason' => count($parts) > 1 || mb_strlen($name) > 255 || count(preg_split('/\s+/', $name)) < 2
                        ? 'Check the name and role copied from the chart.' : null,
                ];
            }
            if ($current === null) {
                $current = ['row' => $number, 'payload' => ['person' => ['name' => null, 'status' => $status], 'details' => []],
                    'reason' => 'Chart data appears before a faculty name.'];
            }
            foreach ([['degree', 'B', 'C', 'D'], ['credential', 'E', 'G', 'F'],
                ['child_experience', 'H', 'J', 'I'], ['adult_experience', 'K', 'M', 'L']] as [$kind, $nameCol, $institutionCol, $dateCol]) {
                $name = $this->value($row, $nameCol);
                $institution = $this->value($row, $institutionCol);
                $date = $this->value($row, $dateCol);
                if ($name !== '' || $institution !== '' || $date !== '') {
                    $parsed = DirectoryDates::parse($date, $row[$dateCol]['excel_date'] ?? false);
                    if ($date !== '' && ! ($row[$dateCol]['excel_date'] ?? false)
                        && preg_match('/^\d{4}-(?:0[1-9]|1[0-2])$/', $date)) {
                        $parsed['start_date'] = null;
                        $current['reason'] = 'Check whether an abbreviated date is a month or an end year.';
                    } elseif ($date !== '' && $parsed['start_date'] === null && ! $parsed['ongoing']) {
                        $current['reason'] = 'Check an unrecognized date in the chart.';
                    }
                    $current['payload']['details'][] = ['kind' => $kind, 'name' => $name ?: null, 'institution' => $institution ?: null,
                        ...$parsed];
                }
            }
            foreach ($sheet['merges'] as $merge) {
                if (preg_match('/^([B-Z]+)(\d+):[A-Z]+(\d+)$/', $merge, $match)
                    && $number >= (int) $match[2] && $number <= (int) $match[3]
                    && (int) $match[2] !== (int) $match[3]) {
                    $current['reason'] = 'Check chart details spanning merged cells.';
                }
            }
        }
        if ($current !== null) {
            $groups[] = $current;
        }

        return $groups;
    }

    private function value(array $row, string $column): string
    {
        return trim((string) ($row[$column]['value'] ?? ''));
    }

    private function checkbox(array $row, string $column): bool
    {
        $value = $row[$column]['value'] ?? false;
        if (! is_bool($value)) {
            throw new RuntimeException("Expected a checkbox value in column {$column}.");
        }

        return $value;
    }

    private function hasData(array $row): bool
    {
        foreach ($row as $cell) {
            if ($cell['value'] !== false && trim((string) $cell['value']) !== '') {
                return true;
            }
        }

        return false;
    }

    private function validateDirectoryHeader(array $header): void
    {
        $expected = ['A' => 'Faculty Status', 'B' => 'Faculty Name LN, FN', 'J' => 'Education', 'K' => 'Phone',
            'L' => 'Personal Email', 'M' => 'CGMS Email', 'N' => 'Address', 'O' => 'City', 'P' => 'State',
            'Q' => 'Zip Code', 'R' => 'Country', 'C' => 'EC', 'D' => 'EL I', 'E' => 'EL II', 'F' => 'EL I-II',
            'G' => 'IT', 'H' => 'SEC', 'I' => 'LDR', 'S' => 'FC', 'T' => 'PA', 'U' => 'OI', 'V' => 'RI',
            'W' => 'PDI', 'X' => 'WBI', 'Y' => 'Prct. Crd', 'Z' => 'Asc. Dir', 'AA' => 'Lev. Dir', 'AB' => 'Adm'];
        foreach ($expected as $column => $value) {
            if (preg_replace('/\s+/', ' ', $this->value($header, $column)) !== $value) {
                throw new RuntimeException("The directory workbook has an unexpected heading in column {$column}.");
            }
        }
    }

    private function validateChartHeaders(array $chart): void
    {
        $active = $chart['ACTIVE - EC Faculty']['rows'][2] ?? [];
        $inactive = $chart['INACTIVE EC Faculty']['rows'][1] ?? [];
        foreach ([[$active, 'B', 'College Degree'], [$active, 'E', 'Montessori Credential'], [$active, 'H', 'Experience teaching children'],
            [$active, 'K', 'Teaching Experience With Adults'], [$inactive, 'C', 'College Degree'],
            [$inactive, 'F', 'Montessori Credential'], [$inactive, 'H', 'Experience teaching children'],
            [$inactive, 'K', 'Teaching Experience With Adults']] as [$row, $column, $expected]) {
            if (stripos($this->value($row, $column), $expected) === false) {
                throw new RuntimeException("The chart workbook has an unexpected heading in column {$column}.");
            }
        }
    }
}
