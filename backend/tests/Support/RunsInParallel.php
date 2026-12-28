<?php

namespace Tests\Support;

use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Runs closures at the same time in separate processes, each with its own
 * database connection, so locks and races behave as they do in production.
 *
 * The usual test transaction would hide the rows from the other processes,
 * so data is committed for real and every table is emptied afterwards.
 */
trait RunsInParallel
{
    use RefreshDatabase;

    /** @return array<int, string|null> */
    protected function connectionsToTransact(): array
    {
        return [];
    }

    protected function tearDown(): void
    {
        Schema::withoutForeignKeyConstraints(function () {
            foreach (Schema::getTableListing(DB::getDatabaseName(), schemaQualified: false) as $table) {
                if ($table !== 'migrations' && DB::table($table)->exists()) {
                    DB::table($table)->truncate();
                }
            }
        });

        parent::tearDown();
    }

    /**
     * @param  array<int, Closure>  $tasks
     * @param  string  $slowQuery  Text of the query that reads the state
     *                             being raced for. Each process pauses after
     *                             it, so an unprotected check always overlaps.
     * @return array<int, mixed> The JSON-encodable result of each task.
     */
    protected function runInParallel(array $tasks, string $slowQuery): array
    {
        if (! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Needs the pcntl extension.');
        }

        // A socket shared between processes would mix their queries.
        DB::disconnect();

        $startAt = microtime(true) + 0.2;
        $children = [];

        foreach ($tasks as $index => $task) {
            $file = tempnam(sys_get_temp_dir(), 'parallel');
            $pid = pcntl_fork();

            if ($pid === 0) {
                $this->runChild($task, $slowQuery, $startAt, $file);
            }

            $children[$index] = [$pid, $file];
        }

        $results = [];

        foreach ($children as $index => [$pid, $file]) {
            pcntl_waitpid($pid, $status);
            $results[$index] = json_decode(file_get_contents($file), true);
            unlink($file);
        }

        return $results;
    }

    private function runChild(Closure $task, string $slowQuery, float $startAt, string $file): never
    {
        try {
            DB::listen(function (QueryExecuted $query) use ($slowQuery) {
                if (str_contains($query->sql, $slowQuery)) {
                    usleep(300_000);
                }
            });

            usleep((int) max(0, ($startAt - microtime(true)) * 1_000_000));
            $result = $task();
        } catch (\Throwable $e) {
            $result = $e::class.': '.$e->getMessage();
        }

        file_put_contents($file, json_encode($result));

        // Leave without running PHPUnit's shutdown code in the child.
        posix_kill(getmypid(), SIGKILL);
        exit;
    }
}
