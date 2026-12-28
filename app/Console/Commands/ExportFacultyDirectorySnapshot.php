<?php

namespace App\Console\Commands;

use App\Faculty\DirectorySnapshot;
use Illuminate\Console\Command;

class ExportFacultyDirectorySnapshot extends Command
{
    protected $signature = 'faculty:export-directory-snapshot {path : New absolute path outside the application}';

    protected $description = 'Export the reviewed faculty directory to a private transfer file';

    public function handle(DirectorySnapshot $snapshot): int
    {
        $result = $snapshot->export($this->argument('path'));
        $this->info("Exported {$result['people']} people, {$result['details']} details, {$result['sources']} sources ({$result['pending']} pending).");
        $this->info("SHA-256: {$result['sha256']}");

        return self::SUCCESS;
    }
}
