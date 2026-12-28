<?php

namespace App\Console\Commands;

use App\Faculty\DirectoryWorkbookImport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ImportFacultyDirectory extends Command
{
    protected $signature = 'faculty:import-directory {directory : Faculty Directory workbook} {chart : Early Childhood Faculty Chart workbook}';

    protected $description = 'Import faculty workbooks and queue possible matches for review';

    public function handle(DirectoryWorkbookImport $import): int
    {
        $totals = DB::transaction(fn () => $import->import($this->argument('directory'), $this->argument('chart')));
        $this->info("Processed {$totals['completed']} entries; {$totals['pending']} need review.");

        return self::SUCCESS;
    }
}
