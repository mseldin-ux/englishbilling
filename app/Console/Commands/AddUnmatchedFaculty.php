<?php

namespace App\Console\Commands;

use App\Faculty\DirectoryIntake;
use Illuminate\Console\Command;

class AddUnmatchedFaculty extends Command
{
    protected $signature = 'faculty:add-unmatched-pending';

    protected $description = 'Add pending faculty sources with no possible existing name or email match';

    public function handle(DirectoryIntake $intake): int
    {
        $totals = $intake->addUnmatchedPending();
        $this->info("Added {$totals['added']} entries; {$totals['needs_review']} still need review for other issues. {$totals['possible_matches']} have possible matches; {$totals['missing_name']} need a usable name.");

        return self::SUCCESS;
    }
}
