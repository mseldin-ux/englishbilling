<?php

namespace App\Console\Commands;

use App\Faculty\DirectoryIntake;
use Illuminate\Console\Command;

class MergeHyphenatedFaculty extends Command
{
    protected $signature = 'faculty:merge-trailing-separator-matches';

    protected $description = 'Clean trailing name separators and merge unambiguous pending matches';

    public function handle(DirectoryIntake $intake): int
    {
        $totals = $intake->mergeTrailingSeparatorMatches();
        $this->info("Merged {$totals['merged']} sources; {$totals['needs_review']} still need review for other issues. Cleaned {$totals['cleaned_names']} directory names; {$totals['uncertain']} matches need review.");

        return self::SUCCESS;
    }
}
