<?php

namespace App\Console\Commands;

use App\Employees\EmployeeModuleSql;
use Illuminate\Console\Command;

class ExportEmployeesSqlCommand extends Command
{
    protected $signature = 'asl:export-employees-sql';

    protected $description = 'Write the employees SQL used for a phpMyAdmin upgrade';

    public function handle(): int
    {
        $path = base_path('deploy/upgrade-employees-module.sql');
        $directory = dirname($path);

        if (! is_dir($directory) && ! mkdir($directory, 0755, true) && ! is_dir($directory)) {
            $this->error('Unable to create '.$directory);

            return self::FAILURE;
        }

        file_put_contents($path, EmployeeModuleSql::upgrade());
        $this->info('Wrote '.$path);

        return self::SUCCESS;
    }
}
