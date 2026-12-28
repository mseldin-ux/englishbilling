<?php

namespace App\Console\Commands;

use App\Faculty\DirectoryIntake;
use Illuminate\Console\Command;

class MergeExactFacultyMatches extends Command
{
    protected $signature = 'faculty:merge-exact-matches';

    protected $description = 'Merge pending faculty sources with exactly one exact name or email match';

    public function handle(DirectoryIntake $intake): int
    {
        $totals = $intake->mergeExactPending();
        $this->info("Merged {$totals['merged']} sources; {$totals['needs_review']} still need review for other issues. {$totals['ambiguous']} had multiple or deleted matches.");

        return self::SUCCESS;
    }
}
