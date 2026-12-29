<?php

namespace App\Faculty;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use JsonException;
use RuntimeException;

class DirectorySnapshot
{
    private const TABLES = ['faculty_directory', 'faculty_directory_details', 'faculty_directory_sources'];

    public function __construct(private DirectoryIntake $intake) {}

    public function export(string $path): array
    {
        $directory = realpath(dirname($path));
        $root = realpath(base_path());
        if (! str_starts_with($path, DIRECTORY_SEPARATOR) || $directory === false || $root === false
            || $directory === $root || str_starts_with($directory, $root.DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('Choose an absolute path in an existing directory outside the application.');
        }

        $snapshot = DB::transaction(function () {
            $this->intake->lock();
            $tables = [];
            foreach (self::TABLES as $table) {
                $tables[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
            }
            $reviewerIds = [];
            foreach ($tables['faculty_directory_sources'] as $source) {
                if (! str_starts_with($source['source_key'], 'workbook:')) {
                    throw new RuntimeException('The directory has non-workbook sources. These require a separate migration plan.');
                }
                if ($source['resolved_by'] !== null) {
                    $reviewerIds[] = $source['resolved_by'];
                }
            }
            $reviewers = DB::table('users')->whereIn('id', array_unique($reviewerIds))->pluck('email', 'id')->all();
            foreach (array_unique($reviewerIds) as $id) {
                if (! isset($reviewers[$id]) || trim((string) $reviewers[$id]) === '') {
                    throw new RuntimeException('A directory reviewer has no email address for account mapping.');
                }
            }

            return ['format' => 1, 'tables' => $tables, 'reviewers' => $reviewers];
        });
        $json = json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $oldUmask = umask(0077);
        try {
            $file = fopen($path, 'x');
        } finally {
            umask($oldUmask);
        }
        if ($file === false) {
            throw new RuntimeException('Cannot create snapshot file; ensure it does not already exist.');
        }
        $complete = false;
        try {
            if (! chmod($path, 0600)) {
                throw new RuntimeException('Cannot restrict snapshot file permissions.');
            }
            $offset = 0;
            while ($offset < strlen($json)) {
                $written = fwrite($file, substr($json, $offset));
                if ($written === false || $written === 0) {
                    throw new RuntimeException('Cannot write the complete snapshot.');
                }
                $offset += $written;
            }
            if (! fflush($file)) {
                throw new RuntimeException('Cannot finish writing the snapshot.');
            }
            $complete = true;
        } finally {
            fclose($file);
            if (! $complete) {
                unlink($path);
            }
        }

        return $this->summary($snapshot['tables'], $json);
    }

    public function reviewerReport(string $path): array
    {
        [$snapshot] = $this->readSnapshot($path);
        $users = DB::table('users')->select('id', 'username', 'email')->get();
        $report = [];
        foreach ($snapshot['reviewers'] as $id => $email) {
            if (! is_string($email) || trim($email) === '') {
                throw new RuntimeException('The snapshot has an invalid reviewer account.');
            }
            $matches = $users->filter(fn ($user) => mb_strtolower(trim((string) $user->email)) === mb_strtolower(trim($email)));
            $report[] = [
                'source_id' => $id,
                'email' => $email,
                'matches' => $matches->map(fn ($user) => $user->id.' ('.$user->username.')')->implode(', '),
                'status' => match ($matches->count()) {
                    0 => 'Missing',
                    1 => 'Matched',
                    default => 'Ambiguous',
                },
            ];
        }

        return $report;
    }

    public function import(string $path, array $reviewerOverrides = [], bool $withoutReviewers = false): array
    {
        [$snapshot, $json] = $this->readSnapshot($path);
        if ($withoutReviewers && $reviewerOverrides !== []) {
            throw new RuntimeException('Reviewer mappings cannot be combined with importing without reviewers.');
        }
        $tableNames = array_keys($snapshot['tables']);
        sort($tableNames);
        $expectedTables = self::TABLES;
        sort($expectedTables);
        if ($tableNames !== $expectedTables) {
            throw new RuntimeException('The snapshot has unexpected directory tables.');
        }
        foreach (self::TABLES as $table) {
            $columns = Schema::getColumnListing($table);
            sort($columns);
            if (! is_array($snapshot['tables'][$table]) || ! array_is_list($snapshot['tables'][$table])) {
                throw new RuntimeException("Invalid snapshot rows for {$table}.");
            }
            foreach ($snapshot['tables'][$table] as $row) {
                if (! is_array($row)) {
                    throw new RuntimeException("Invalid snapshot row for {$table}.");
                }
                $keys = array_keys($row);
                sort($keys);
                if ($keys !== $columns) {
                    throw new RuntimeException("Snapshot columns do not match {$table}; check application versions.");
                }
                foreach ($row as $value) {
                    if ($value !== null && ! is_scalar($value)) {
                        throw new RuntimeException("Invalid snapshot value for {$table}.");
                    }
                }
            }
        }

        return DB::transaction(function () use ($snapshot, $json, $reviewerOverrides, $withoutReviewers) {
            $this->intake->lock();
            foreach (self::TABLES as $table) {
                if (DB::table($table)->exists()) {
                    throw new RuntimeException('The destination directory is not empty; no data was imported.');
                }
            }
            $allUsers = DB::table('users')->select('id', 'email')->get();
            $users = $allUsers->groupBy(fn ($user) => mb_strtolower(trim((string) $user->email)));
            $usersById = $allUsers->keyBy('id');
            foreach ($reviewerOverrides as $id => $destinationId) {
                if (! ctype_digit((string) $id) || ! ctype_digit((string) $destinationId)
                    || (int) $id < 1 || (int) $destinationId < 1
                    || ! array_key_exists($id, $snapshot['reviewers']) || ! $usersById->has((int) $destinationId)) {
                    throw new RuntimeException('A reviewer mapping has an unknown source or destination user; no data was imported.');
                }
            }
            $reviewers = [];
            foreach ($snapshot['reviewers'] as $id => $email) {
                if (! is_string($email) || trim($email) === '') {
                    throw new RuntimeException('The snapshot has an invalid reviewer account.');
                }
                if ($withoutReviewers) {
                    $reviewers[$id] = null;

                    continue;
                }
                if (array_key_exists($id, $reviewerOverrides)) {
                    $reviewers[$id] = (int) $reviewerOverrides[$id];

                    continue;
                }
                $matches = $users->get(mb_strtolower(trim($email)), collect());
                if ($matches->count() !== 1) {
                    throw new RuntimeException('A reviewer email is missing or ambiguous on the destination. Run faculty:inspect-directory-reviewers; no data was imported.');
                }
                $reviewers[$id] = $matches->first()->id;
            }
            $tables = $snapshot['tables'];
            foreach ($tables['faculty_directory_sources'] as &$source) {
                if (! is_string($source['source_key']) || ! str_starts_with($source['source_key'], 'workbook:')) {
                    throw new RuntimeException('The snapshot has non-workbook sources requiring a separate migration plan.');
                }
                if ($source['resolved_by'] !== null) {
                    if (! array_key_exists($source['resolved_by'], $reviewers)) {
                        throw new RuntimeException('The snapshot is missing a reviewer mapping.');
                    }
                    $source['resolved_by'] = $reviewers[$source['resolved_by']];
                }
            }
            unset($source);
            foreach (self::TABLES as $table) {
                foreach (array_chunk($tables[$table], 100) as $rows) {
                    DB::table($table)->insert($rows);
                }
            }

            return $this->summary($tables, $json);
        });
    }

    private function readSnapshot(string $path): array
    {
        $json = file_get_contents($path);
        if ($json === false) {
            throw new RuntimeException('Cannot read snapshot file.');
        }
        try {
            $snapshot = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('The snapshot is not valid JSON.', previous: $exception);
        }
        if (! is_array($snapshot) || ($snapshot['format'] ?? null) !== 1 || ! is_array($snapshot['tables'] ?? null)
            || ! is_array($snapshot['reviewers'] ?? null)) {
            throw new RuntimeException('The snapshot format is invalid or unsupported.');
        }

        return [$snapshot, $json];
    }

    private function summary(array $tables, string $json): array
    {
        return [
            'people' => count($tables['faculty_directory']),
            'details' => count($tables['faculty_directory_details']),
            'sources' => count($tables['faculty_directory_sources']),
            'pending' => count(array_filter($tables['faculty_directory_sources'], fn ($source) => $source['state'] === 'pending')),
            'sha256' => hash('sha256', $json),
        ];
    }
}
