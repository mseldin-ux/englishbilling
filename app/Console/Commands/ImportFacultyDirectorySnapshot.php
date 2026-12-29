<?php

namespace App\Console\Commands;

use App\Faculty\DirectorySnapshot;
use Illuminate\Console\Command;

class ImportFacultyDirectorySnapshot extends Command
{
    protected $signature = 'faculty:import-directory-snapshot
        {path : Absolute path to a directory snapshot}
        {--reviewer=* : Explicit source-user-ID:destination-user-ID mapping; repeat as needed}
        {--without-reviewers : Import without linking historical reviews to user accounts}';

    protected $description = 'Import a faculty directory snapshot into empty directory tables';

    public function handle(DirectorySnapshot $snapshot): int
    {
        $overrides = [];
        foreach ($this->option('reviewer') as $mapping) {
            if (! preg_match('/^([1-9]\d*):([1-9]\d*)$/', $mapping, $parts) || array_key_exists($parts[1], $overrides)) {
                $this->error('Each reviewer mapping must be a unique source-user-ID:destination-user-ID pair.');

                return self::FAILURE;
            }
            $overrides[$parts[1]] = $parts[2];
        }
        $withoutReviewers = $this->option('without-reviewers');
        if ($withoutReviewers && $overrides !== []) {
            $this->error('Do not combine --without-reviewers with --reviewer.');

            return self::FAILURE;
        }
        $result = $snapshot->import($this->argument('path'), $overrides, $withoutReviewers);
        $this->info("Imported {$result['people']} people, {$result['details']} details, {$result['sources']} sources ({$result['pending']} pending).");
        $this->info("SHA-256: {$result['sha256']}");
        if ($withoutReviewers) {
            $this->warn('Historical review user links were omitted; review status and timestamps were preserved.');
        }

        return self::SUCCESS;
    }
}
