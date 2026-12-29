<?php

namespace App\Console\Commands;

use App\Faculty\DirectorySnapshot;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class InspectFacultyDirectoryReviewers extends Command
{
    protected $signature = 'faculty:inspect-directory-reviewers
        {path : Absolute path to a directory snapshot}
        {--list-users : Also list destination user IDs and email addresses}';

    protected $description = 'Check snapshot reviewer identities against destination users';

    public function handle(DirectorySnapshot $snapshot): int
    {
        $report = $snapshot->reviewerReport($this->argument('path'));
        $this->table(['Source user ID', 'Source email', 'Destination user IDs (usernames)', 'Status'], $report);
        if ($this->option('list-users')) {
            $users = DB::table('users')->select('id', 'username', 'email')->orderBy('id')->get()->map(fn ($user) => (array) $user)->all();
            $this->table(['Destination user ID', 'Username', 'Email'], $users);
        }

        return collect($report)->every(fn ($reviewer) => $reviewer['status'] === 'Matched') ? self::SUCCESS : self::FAILURE;
    }
}
