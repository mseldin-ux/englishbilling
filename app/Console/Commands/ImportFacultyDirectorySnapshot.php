<?php

namespace App\Console\Commands;

use App\Faculty\DirectorySnapshot;
use Illuminate\Console\Command;

class ImportFacultyDirectorySnapshot extends Command
{
    protected $signature = 'faculty:import-directory-snapshot {path : Absolute path to a directory snapshot}';

    protected $description = 'Import a faculty directory snapshot into empty directory tables';

    public function handle(DirectorySnapshot $snapshot): int
    {
        $result = $snapshot->import($this->argument('path'));
        $this->info("Imported {$result['people']} people, {$result['details']} details, {$result['sources']} sources ({$result['pending']} pending).");
        $this->info("SHA-256: {$result['sha256']}");

        return self::SUCCESS;
    }
}
