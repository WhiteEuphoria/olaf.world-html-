<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Throwable;

class MigrateSqliteToMysql extends Command
{
    use ConfirmableTrait;

    protected $signature = 'db:sqlite-to-mysql
        {--source=sqlite_legacy : Source SQLite connection name}
        {--target=mysql : Target MySQL / MariaDB connection name}
        {--chunk=500 : Rows per insert batch}
        {--skip-migrate : Skip running migrations on the target connection}
        {--skip-table=* : Extra tables to skip (migrations skipped automatically)}
        {--force : Force the operation to run when in production}';

    protected $description = 'Copy data from SQLite to MySQL while preserving existing rows';

    public function handle(): int
    {
        if (! $this->confirmToProceed()) {
            return self::SUCCESS;
        }

        $sourceName = (string) $this->option('source');
        $targetName = (string) $this->option('target');
        $chunkSize = max(1, (int) $this->option('chunk'));
        $skipTables = collect($this->option('skip-table'))
            ->filter()
            ->map(fn ($table) => strtolower((string) $table))
            ->push('migrations')
            ->unique()
            ->all();

        try {
            $source = DB::connection($sourceName);
            $target = DB::connection($targetName);

            $source->getPdo();
            $target->getPdo();
        } catch (Throwable $e) {
            $this->error('Database connection failed: '.$e->getMessage());

            return self::FAILURE;
        }

        if ($source->getDriverName() !== 'sqlite') {
            $this->error("Source connection [{$sourceName}] must be SQLite.");

            return self::FAILURE;
        }

        if (! in_array($target->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->error("Target connection [{$targetName}] must be MySQL or MariaDB.");

            return self::FAILURE;
        }

        $sourcePath = (string) $source->getConfig('database');
        if ($sourcePath === '' || ! File::exists($sourcePath)) {
            $this->error("SQLite file not found at [{$sourcePath}].");

            return self::FAILURE;
        }

        $this->info("Source SQLite: {$sourcePath}");
        $this->info("Target MySQL DB: ".($target->getConfig('database') ?: 'not set'));

        if (! $this->option('skip-migrate')) {
            $this->info("Running migrations on [{$targetName}]...");
            Artisan::call('migrate', [
                '--database' => $targetName,
                '--force' => true,
            ]);
            $this->line(trim(Artisan::output()));
        }

        $tables = collect(
            $source->select("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'")
        )
            ->pluck('name')
            ->filter()
            ->reject(fn ($name) => in_array(strtolower((string) $name), $skipTables, true))
            ->values();

        if ($tables->isEmpty()) {
            $this->warn('No source tables found to migrate.');

            return self::SUCCESS;
        }

        $target->statement('SET FOREIGN_KEY_CHECKS=0');
        $status = self::SUCCESS;

        foreach ($tables as $table) {
            if (! $target->getSchemaBuilder()->hasTable($table)) {
                $this->warn("Skipping [{$table}] because it does not exist on [{$targetName}].");
                continue;
            }

            $targetCount = (int) $target->table($table)->count();
            if ($targetCount > 0) {
                $this->error("Target table [{$table}] already has {$targetCount} rows. Aborting to avoid duplicates.");
                $status = self::FAILURE;
                break;
            }

            $rows = $source->table($table)->get();

            if ($rows->isEmpty()) {
                $this->line("{$table}: empty, skipped");
                continue;
            }

            foreach ($rows->chunk($chunkSize) as $chunk) {
                $target->table($table)->insert(
                    $chunk->map(fn ($row) => (array) $row)->all()
                );
            }

            $this->info("{$table}: copied {$rows->count()} rows");
        }

        $target->statement('SET FOREIGN_KEY_CHECKS=1');

        if ($status === self::SUCCESS) {
            $this->info('SQLite -> MySQL data copy completed. Point DB_CONNECTION to mysql and verify the data.');
        }

        return $status;
    }
}
