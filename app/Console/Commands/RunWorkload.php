<?php

namespace App\Console\Commands;

use App\Demo\Workload;
use Illuminate\Console\Command;

class RunWorkload extends Command
{
    protected $signature = 'demo:workload
        {mode : before (broken handler, no retries) or after (the fix)}
        {--run=1}
        {--a-jobs=40}
        {--b-jobs=20}
        {--rate-limit-seconds=10}
        {--latency=100 : fake upstream latency in ms}
        {--timeout=180}';

    protected $description = 'Run the two-account workload through Horizon and save the measurements';

    public function handle(Workload $workload): int
    {
        $mode = $this->argument('mode');
        if (! in_array($mode, ['before', 'after'], true)) {
            $this->error('mode must be before or after');

            return self::INVALID;
        }

        $result = $workload->run($mode, [
            'run' => (int) $this->option('run'),
            'a_jobs' => (int) $this->option('a-jobs'),
            'b_jobs' => (int) $this->option('b-jobs'),
            'rate_limit_seconds' => (int) $this->option('rate-limit-seconds'),
            'latency_ms' => (int) $this->option('latency'),
            'timeout_seconds' => (int) $this->option('timeout'),
            'horizon_processes' => config('horizon.defaults.supervisor-1.maxProcesses'),
            'per_account_concurrency' => \App\Refresh\AccountGate::CONCURRENCY_PER_ACCOUNT,
        ], fn (string $line) => $this->line($line));

        $dir = config('demo.results_path');
        @mkdir($dir, 0755, true);
        $file = "{$dir}/{$mode}-{$result['run']}.json";
        file_put_contents($file, json_encode($result, JSON_PRETTY_PRINT));

        $this->table(['account', ...array_keys($result['accounts']['a'])],
            collect($result['accounts'])->map(fn ($row, $name) => [$name, ...array_values($row)])->values()->all());
        $this->info('saved '.str_replace(base_path().'/', '', $file));

        return self::SUCCESS;
    }
}
